<?php

declare(strict_types=1);

namespace App\Http\Controllers\Maintenance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\MaintenancePlan;
use App\Models\RoleAssignment;
use App\Models\SupportCall;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;
use App\Services\Maintenance\Maintenance;
use App\Services\Maintenance\MaintenanceRefused;
use App\Support\Cents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Preventive maintenance and work orders (spec section 33). */
class MaintenanceController extends Controller
{
    public function __construct(private readonly Maintenance $maintenance, private readonly AccessResolver $access) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', WorkOrder::class);
        $show = in_array($request->query('show'), ['open', 'overdue', 'done', 'all', 'plans'], true) ? (string) $request->query('show') : 'open';
        $today = now()->toDateString();
        $manage = $request->user()->can('manage', WorkOrder::class);

        $orders = $this->access->limitByAssetColumn(WorkOrder::query(), $request->user(), Permission::MaintenanceView)->with(['asset:id,asset_number,description', 'assignee:id,name'])
            ->when($show === 'open', fn ($q) => $q->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS]))
            ->when($show === 'overdue', fn ($q) => $q->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS])->where('due_on', '<', $today))
            ->when($show === 'done', fn ($q) => $q->whereIn('status', [WorkOrder::DONE, WorkOrder::CANCELLED]))
            ->orderByRaw("case when status in ('open','in_progress') then 0 else 1 end")->orderBy('due_on')->orderBy('id')
            ->paginate((int) config('assets.per_page'))->withQueryString();

        return view('maintenance.index', [
            'show' => $show, 'orders' => $orders, 'today' => $today, 'manage' => $manage, 'overdue' => $this->maintenance->overdueCount(null, $request->user()),
            'plans' => $show === 'plans' ? $this->access->limitByAssetColumn(MaintenancePlan::query(), $request->user(), Permission::MaintenanceView)->with(['asset:id,asset_number,description', 'category:id,name'])->orderByDesc('active')->orderBy('next_due_on')->limit(200)->get() : collect(),
            'categories' => $manage ? AssetCategory::query()->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    public function show(Request $request, WorkOrder $order): View
    {
        Gate::authorize('view', $order);
        $order->load(['asset:id,asset_number,description', 'assignee:id,name', 'plan:id,name']);
        $workers = $request->user()->can('manage', WorkOrder::class)
            ? User::query()->whereIn('id', RoleAssignment::query()->pluck('user_id')->unique())->orderBy('name')->get(['id', 'name'])->filter(fn (User $u) => $this->access->can($u, Permission::MaintenanceWork))->values()
            : collect();

        return view('maintenance.show', [
            'order' => $order, 'canManage' => $request->user()->can('manage', $order), 'canWork' => $request->user()->can('work', $order) && $order->isOpen(), 'workers' => $workers,
            'history' => AuditEntry::query()->where('subject_type', 'work_order')->where('subject_id', $order->getKey())->orderBy('seq')->limit(50)->get(['action', 'created_at', 'actor_id', 'reason']),
            'cost' => $order->cost_cents === null ? null : Cents::format((int) $order->cost_cents),
            'call' => $this->visibleCall($request->user(), $order->support_call_id),
        ]);
    }

    public function storePlan(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WorkOrder::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'target' => ['required', 'in:asset,category'], 'asset_number' => ['nullable', 'string', 'max:40'], 'asset_category_id' => ['nullable', 'integer'],
            'interval_days' => ['required', 'integer', 'min:1', 'max:3650'], 'next_due_on' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->run(function () use ($request, $data): void {
            $assetId = $data['target'] === 'asset' ? $this->access->limitAssets(Asset::query(), $request->user(), Permission::MaintenanceManage)->where('asset_number', trim((string) ($data['asset_number'] ?? '')))->value('id') : null;

            if ($data['target'] === 'asset' && $assetId === null) {
                throw new MaintenanceRefused('No asset has that asset number.');
            }

            $this->maintenance->createPlan($request->user(), [
                'name' => $data['name'], 'asset_id' => $assetId, 'asset_category_id' => $data['target'] === 'category' ? ($data['asset_category_id'] ?? null) : null,
                'interval_days' => (int) $data['interval_days'], 'next_due_on' => $data['next_due_on'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);
        }, 'The plan is saved.', route('maintenance.index', ['show' => 'plans']));
    }

    public function togglePlan(Request $request, MaintenancePlan $plan): RedirectResponse
    {
        Gate::authorize('manage', $plan);
        $this->maintenance->setActive($request->user(), $plan, ! $plan->active);

        return redirect()->route('maintenance.index', ['show' => 'plans'])->with('status', $plan->active ? 'The plan runs again.' : 'The plan is paused.');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WorkOrder::class);
        $data = $request->validate([
            'asset_number' => ['required', 'string', 'max:40'], 'title' => ['required', 'string', 'max:160'], 'due_on' => ['required', 'date'], 'call_reference' => ['nullable', 'string', 'max:20'],
            'assigned_to' => ['nullable', 'integer'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $order = null;

        $response = $this->run(function () use ($request, $data, &$order): void {
            $assetId = $this->access->limitAssets(Asset::query(), $request->user(), Permission::MaintenanceManage)->where('asset_number', trim($data['asset_number']))->value('assets.id') ?? throw new MaintenanceRefused('No asset has that asset number.');
            $callId = blank($data['call_reference'] ?? null) ? null : ($this->visibleCallByReference($request->user(), trim((string) $data['call_reference']))?->getKey() ?? throw new MaintenanceRefused('No support call has that reference.'));
            $order = $this->maintenance->raise($request->user(), ['asset_id' => $assetId, 'title' => $data['title'], 'due_on' => $data['due_on'], 'support_call_id' => $callId, 'assigned_to' => $data['assigned_to'] ?? null, 'notes' => $data['notes'] ?? null]);
        }, 'The work order is raised.');

        return $order === null ? $response : redirect()->route('maintenance.show', $order)->with('status', "Raised as {$order->reference}.");
    }

    public function assign(Request $request, WorkOrder $order): RedirectResponse
    {
        Gate::authorize('manage', $order);
        $data = $request->validate(['assigned_to' => ['nullable', 'integer']]);

        return $this->run(fn () => $this->maintenance->assign($request->user(), $order, empty($data['assigned_to']) ? null : User::query()->findOrFail($data['assigned_to'])), 'Assigned.', route('maintenance.show', $order));
    }

    public function start(Request $request, WorkOrder $order): RedirectResponse
    {
        Gate::authorize('work', $order);

        return $this->run(fn () => $this->maintenance->start($request->user(), $order), 'The work has started.', route('maintenance.show', $order));
    }

    public function complete(Request $request, WorkOrder $order): RedirectResponse
    {
        Gate::authorize('work', $order);
        $data = $request->validate(['cost' => ['nullable', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:2000'], 'completed_on' => ['nullable', 'date']]);
        $cost = blank($data['cost'] ?? null) ? null : Cents::parse($data['cost']);

        if (! blank($data['cost'] ?? null) && $cost === null) {
            return back()->withInput()->withErrors(['maintenance' => 'That cost is not an amount.']);
        }

        return $this->run(fn () => $this->maintenance->complete($request->user(), $order, $cost, $data['notes'] ?? null, $data['completed_on'] ?? null), 'The work order is done.', route('maintenance.show', $order));
    }

    public function cancel(Request $request, WorkOrder $order): RedirectResponse
    {
        Gate::authorize('manage', $order);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->run(fn () => $this->maintenance->cancel($request->user(), $order, $data['reason']), 'The work order is cancelled.', route('maintenance.show', $order));
    }

    /** The call a work order points at, only if the person may see that call (a narrowed role never learns of another department's call through it). */
    private function visibleCall(User $user, ?int $callId): ?SupportCall
    {
        $call = $callId === null ? null : SupportCall::query()->find($callId, ['id', 'reference', 'title', 'requester_id']);

        return $call !== null && Gate::forUser($user)->allows('view', $call) ? $call : null;
    }

    private function visibleCallByReference(User $user, string $reference): ?SupportCall
    {
        $call = SupportCall::query()->where('reference', $reference)->first();

        return $call !== null && Gate::forUser($user)->allows('view', $call) ? $call : null;
    }

    /** @param  callable(): mixed  $do */
    private function run(callable $do, string $done, ?string $to = null): RedirectResponse
    {
        try {
            $do();
        } catch (MaintenanceRefused $e) {
            return back()->withInput()->withErrors(['maintenance' => $e->getMessage()]);
        }

        return ($to === null ? back() : redirect($to))->with('status', $done);
    }
}
