<?php

namespace App\Http\Controllers\Register;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssetRequest;
use App\Models\Asset;
use App\Models\ConditionAssessment;
use App\Models\Disposal;
use App\Models\Movement;
use App\Models\MovementItem;
use App\Services\Audit\AuditLog;
use App\Services\Condition\ConditionScale;
use App\Services\Register\AssetChanges;
use App\Services\Register\AssetRegister;
use App\Support\HistoryNames;
use App\Support\RegisterOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssetController extends Controller
{
    public function __construct(private readonly AssetRegister $register, private readonly AssetChanges $changes) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Asset::class);

        $filters = $this->register->filters($request);
        $sort = array_key_exists((string) $request->query('sort'), AssetRegister::SORTS) ? (string) $request->query('sort') : 'asset_number';
        $direction = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $assets = $this->register->query($request->user(), $filters, $sort, $direction)
            ->with(['category:id,name', 'department:id,name', 'location:id,name,parent_id', 'custodian:id,name'])
            ->paginate((int) config('assets.per_page'))->withQueryString();

        return view('register.assets.index', [
            'assets' => $assets, 'filters' => $filters, 'sort' => $sort, 'direction' => $direction, 'options' => $this->options(),
            'canCreate' => $request->user()->can('create', Asset::class), 'canExport' => $request->user()->can('export', Asset::class),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Asset::class);

        return view('register.assets.form', ['asset' => new Asset(['status' => AssetStatus::Active, 'condition' => AssetCondition::Good, 'ownership' => AssetOwnership::Owned, 'depreciation_method' => 'none']), 'options' => $this->options(), 'entryStates' => AssetChanges::ENTRY_STATES]);
    }

    public function store(AssetRequest $request): RedirectResponse
    {
        Gate::authorize('create', Asset::class);

        $asset = $this->changes->create($request->user(), $request->assetFields() + ['lifecycle' => $request->input('lifecycle')]);

        return redirect()->route('assets.show', $asset)->with('status', 'The asset is registered and waits for someone else to approve it.');
    }

    public function show(Request $request, Asset $asset): View
    {
        Gate::authorize('view', $asset);

        $asset->load(['category', 'department', 'costCentre', 'location', 'custodian', 'previousCustodian', 'previousLocation']);

        $changes = $asset->changes()->with('user:id,name')->limit(200)->get();
        $approvals = $asset->approvals()->with(['proposer:id,name', 'decider:id,name'])->limit(50)->get();

        $user = $request->user();
        $assessments = ConditionAssessment::query()->where('asset_id', $asset->getKey())->with('assessor:id,name')->orderByDesc('assessed_on')->orderByDesc('id')->limit(20)->get();
        $moves = MovementItem::query()->where('asset_id', $asset->getKey())->with('movement.requester:id,name')->orderByDesc('id')->limit(20)->get();
        $disposals = Disposal::query()->where('asset_id', $asset->getKey())->orderByDesc('id')->limit(5)->get();

        return view('register.assets.show', [
            'assessments' => $assessments, 'moves' => $moves, 'disposals' => $disposals, 'scale' => app(ConditionScale::class),
            'asset' => $asset,
            'names' => HistoryNames::for($changes, $approvals),
            'changes' => $changes,
            'approvals' => $approvals,
            'can' => [
                'update' => $request->user()->can('update', $asset), 'transition' => $request->user()->can('transition', $asset), 'archive' => $request->user()->can('archive', $asset),
                'assess' => $user->can('create', [ConditionAssessment::class, $asset]), 'move' => $user->can('create', Movement::class) && ! $asset->isArchived() && ! $asset->pending_approval,
                'dispose' => $user->can('create', [Disposal::class, $asset]) && ! $asset->isArchived() && ! $asset->pending_approval && $asset->lifecycle->pathToDisposed() !== null,
            ],
            'next' => $asset->lifecycle->next(),
        ]);
    }

    public function edit(Asset $asset): View
    {
        Gate::authorize('update', $asset);

        return view('register.assets.form', ['asset' => $asset, 'options' => $this->options(), 'entryStates' => []]);
    }

    public function update(AssetRequest $request, Asset $asset): RedirectResponse
    {
        Gate::authorize('update', $asset);

        $result = $this->changes->update($request->user(), $asset, $request->assetFields(), $request->input('reason'));

        $message = $result['requests']->isNotEmpty()
            ? 'Saved. '.$result['requests']->count().' change'.($result['requests']->count() === 1 ? '' : 's').' wait for someone else to approve.'
            : ($result['applied'] === [] ? 'Nothing changed.' : 'Saved.');

        return redirect()->route('assets.show', $asset)->with('status', $message);
    }

    public function export(Request $request, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', Asset::class);

        $filters = $this->register->filters($request);
        $query = $this->register->query($request->user(), $filters)->with(['category', 'department', 'costCentre', 'location', 'custodian']);
        $limit = (int) config('assets.export_limit');
        $count = (clone $query)->count();

        $audit->record('asset.exported', ['subject_type' => 'asset_register', 'after' => ['filters' => $filters, 'rows' => min($count, $limit)]]);

        return response()->streamDownload(function () use ($query, $limit): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $this->register->csvHeader());
            $written = 0;

            foreach ($query->lazyById(500, 'assets.id', 'id') as $asset) {
                if ($written++ >= $limit) {
                    break;
                }

                fputcsv($out, $this->register->csvRow($asset));
            }

            fclose($out);
        }, 'assets-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'categories' => RegisterOptions::categories(), 'departments' => RegisterOptions::departments(), 'costCentres' => RegisterOptions::costCentres(),
            'locations' => RegisterOptions::locations(), 'custodians' => RegisterOptions::custodians(),
            'lifecycles' => AssetLifecycle::cases(), 'statuses' => AssetStatus::cases(), 'conditions' => AssetCondition::cases(), 'ownerships' => AssetOwnership::cases(),
        ];
    }
}
