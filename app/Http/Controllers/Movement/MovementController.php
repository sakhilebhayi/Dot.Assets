<?php

declare(strict_types=1);

namespace App\Http\Controllers\Movement;

use App\Enums\MovementStatus;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\Movement;
use App\Models\MovementItem;
use App\Models\RegisterDocument;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Media\MediaRefused;
use App\Services\Media\RegisterDocuments;
use App\Services\Movement\MovementRefused;
use App\Services\Movement\Movements;
use App\Services\Register\AssetRegister;
use App\Support\RegisterOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MovementController extends Controller
{
    public function __construct(private readonly Movements $movements, private readonly RegisterDocuments $documents) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Movement::class);

        $filters = $this->filters($request);
        $movements = $this->query($request, $filters)->with(['requester:id,name', 'toLocation:id,name', 'toDepartment:id,name'])->withCount('items')->orderByDesc('movements.id')
            ->paginate((int) config('assets.per_page'))->withQueryString();

        return view('movements.index', [
            'movements' => $movements, 'filters' => $filters, 'statuses' => MovementStatus::cases(),
            'overdue' => $this->movements->overdue()->whereIn('movements.id', $this->movements->visibleTo($request->user())->select('movements.id'))->count(),
            'canRequest' => $request->user()->can('create', Movement::class), 'canExport' => $request->user()->can('export', Movement::class),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Movement::class);

        $prefill = collect((array) $request->query('asset', []))->map(fn ($id) => (int) $id)->filter()->take(Movements::MAX_ASSETS)->all();
        $numbers = $prefill === [] ? '' : Asset::query()->whereIn('id', $prefill)->orderBy('asset_number')->pluck('asset_number')->implode("\n");

        return view('movements.create', ['options' => $this->options(), 'numbers' => old('assets', $numbers), 'max' => Movements::MAX_ASSETS]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Movement::class);

        $data = $request->validate([
            'assets' => ['required', 'string', 'max:20000'],
            'to_department_id' => ['nullable', 'integer'], 'to_cost_centre_id' => ['nullable', 'integer'], 'to_location_id' => ['nullable', 'integer'], 'to_custodian_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:500'], 'planned_on' => ['required', 'date_format:Y-m-d'], 'expected_arrival_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        [$ids, $unknown] = $this->resolve($data['assets']);

        if ($unknown !== []) {
            return back()->withInput()->withErrors(['assets' => 'These are not in the register: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ' and '.(count($unknown) - 10).' more' : '').'.']);
        }

        try {
            $movement = $this->movements->request($request->user(), $ids, [
                'department_id' => $data['to_department_id'] ?? null, 'cost_centre_id' => $data['to_cost_centre_id'] ?? null,
                'location_id' => $data['to_location_id'] ?? null, 'custodian_id' => $data['to_custodian_id'] ?? null,
            ], $data['reason'], $data['planned_on'], $data['expected_arrival_on'] ?? null);
        } catch (MovementRefused $e) {
            return back()->withInput()->withErrors(['assets' => $e->getMessage()] + ($e->assets === [] ? [] : ['problems' => collect($e->assets)->map(fn ($why, $number) => "{$number}: {$why}")->values()->all()]));
        }

        return redirect()->route('movements.show', $movement)->with('status', 'Requested. Someone else has to approve it before the assets move.');
    }

    public function show(Request $request, Movement $movement): View
    {
        Gate::authorize('view', $movement);

        $user = $request->user();
        $movement->load(['requester:id,name', 'decider:id,name', 'toDepartment:id,name', 'toCostCentre:id,code,name', 'toLocation', 'toCustodian:id,name,user_id']);
        $items = $movement->items()->with(['asset:id,asset_number,description,barcode', 'fromDepartment:id,name', 'fromCostCentre:id,code,name', 'fromLocation', 'fromCustodian:id,name'])->orderBy('id')->get();
        $history = AuditEntry::query()->where('subject_type', 'movement')->where('subject_id', $movement->getKey())->with('actor:id,name')->orderBy('id')->get();
        $documents = RegisterDocument::query()->where('subject_type', 'movement')->where('subject_id', $movement->getKey())->with('uploader:id,name')->orderBy('id')->get();
        $open = $movement->status->isOpen();

        return view('movements.show', [
            'movement' => $movement, 'items' => $items, 'history' => $history, 'documents' => $documents, 'overdue' => $movement->isOverdue(),
            'can' => [
                'decide' => $open && $movement->status === MovementStatus::Requested && $user->can('decide', $movement) && $movement->requested_by !== $user->getKey(),
                'dispatch' => $movement->status === MovementStatus::Approved && $user->can('dispatch', $movement),
                'receive' => $movement->status === MovementStatus::InTransit && $user->can('receive', $movement),
                'cancel' => $open && $user->can('cancel', $movement), 'attach' => $open && $user->can('attach', $movement),
            ],
            'isRequester' => $movement->requested_by === $user->getKey(),
        ]);
    }

    public function decide(Request $request, Movement $movement): RedirectResponse
    {
        Gate::authorize('decide', $movement);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->movements->decide($request->user(), $movement, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (MovementRefused|ApprovalRefused $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'approve' ? 'Approved. It can be sent off now.' : 'Rejected.');
    }

    public function dispatch(Request $request, Movement $movement): RedirectResponse
    {
        Gate::authorize('dispatch', $movement);
        $data = $request->validate(['expected_arrival_on' => ['nullable', 'date_format:Y-m-d']]);

        try {
            $this->movements->dispatch($request->user(), $movement, $data['expected_arrival_on'] ?? null);
        } catch (MovementRefused $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('status', 'Marked as sent. It is in transit until the assets are scanned at the other end.');
    }

    public function scan(Request $request, Movement $movement): RedirectResponse
    {
        Gate::authorize('receive', $movement);
        $data = $request->validate(['code' => ['required', 'string', 'max:120']]);

        try {
            $item = $this->movements->scan($request->user(), $movement, $data['code']);
        } catch (MovementRefused $e) {
            return back()->withErrors(['code' => $e->getMessage()])->withInput();
        }

        return back()->with('status', ($item->asset->asset_number ?? 'The asset').' is here.');
    }

    public function complete(Request $request, Movement $movement): RedirectResponse
    {
        Gate::authorize('receive', $movement);

        try {
            $counts = $this->movements->complete($request->user(), $movement);
        } catch (MovementRefused $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        $note = $counts['applied'].' moved in the register.'.($counts['skipped'] > 0 ? ' '.$counts['skipped'].' not applied because the register had changed.' : '').($counts['not_received'] > 0 ? ' '.$counts['not_received'].' not received.' : '');

        return back()->with('status', 'Confirmed. '.$note);
    }

    public function cancel(Request $request, Movement $movement): RedirectResponse
    {
        Gate::authorize('cancel', $movement);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);

        try {
            $this->movements->cancel($request->user(), $movement, $data['note']);
        } catch (MovementRefused $e) {
            return back()->withErrors(['movement' => $e->getMessage()]);
        }

        return back()->with('status', 'Cancelled. The assets are free to move again.');
    }

    public function attach(Request $request, Movement $movement): RedirectResponse
    {
        Gate::authorize('attach', $movement);
        $request->validate(['document' => ['required', 'file']]);

        try {
            $this->documents->store($request->user(), 'movement', $movement, $request->file('document'));
        } catch (MediaRefused $e) {
            return back()->withErrors(['document' => $e->getMessage()]);
        }

        return back()->with('status', 'Attached.');
    }

    public function document(RegisterDocument $document): Response
    {
        abort_unless($document->subject_type === 'movement', 404);
        $movement = Movement::query()->findOrFail($document->subject_id);
        Gate::authorize('view', $movement);

        $bytes = $this->documents->contents($document);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => $document->mime, 'Content-Disposition' => 'attachment; filename="'.addcslashes($document->original_name, '"\\').'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function export(Request $request, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', Movement::class);

        $filters = $this->filters($request);
        $limit = (int) config('assets.export_limit');
        $audit->record('movement.exported', ['subject_type' => 'movement_register', 'after' => ['filters' => $filters]]);

        return response()->streamDownload(function () use ($request, $filters, $register, $limit): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Reference', 'Status', 'Asset number', 'Asset', 'Line result', 'From department', 'From cost centre', 'From location', 'From custodian', 'To department', 'To cost centre', 'To location', 'To custodian', 'Reason', 'Planned', 'Expected arrival', 'Requested by', 'Approved by', 'Received']);
            $written = 0;

            foreach ($this->query($request, $filters)->with(['requester:id,name', 'decider:id,name', 'toDepartment:id,name', 'toCostCentre:id,code,name', 'toLocation', 'toCustodian:id,name'])->orderBy('movements.id')->lazyById(200, 'movements.id', 'id') as $m) {
                foreach ($m->items()->with(['asset:id,asset_number,description', 'fromDepartment:id,name', 'fromCostCentre:id,code,name', 'fromLocation', 'fromCustodian:id,name'])->get() as $item) {
                    if ($written++ >= $limit) {
                        break 2;
                    }

                    fputcsv($out, array_map([$register, 'guard'], [
                        $m->reference, $m->status->label(), (string) $item->asset?->asset_number, (string) $item->asset?->description, $item->status->label(), (string) $item->fromDepartment?->name,
                        (string) $item->fromCostCentre?->code, (string) $item->fromLocation?->path(), (string) $item->fromCustodian?->name, (string) $m->toDepartment?->name, (string) $m->toCostCentre?->code,
                        (string) $m->toLocation?->path(), (string) $m->toCustodian?->name, $m->reason, $m->planned_on->toDateString(), (string) $m->expected_arrival_on?->toDateString(),
                        (string) $m->requester?->name, (string) $m->decider?->name, (string) $m->received_at?->toDateString(),
                    ]));
                }
            }

            fclose($out);
        }, 'movements-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array{status: string|null, q: string|null, overdue: bool} */
    private function filters(Request $request): array
    {
        $status = $request->query('status');

        return [
            'status' => is_string($status) && MovementStatus::tryFrom($status) ? $status : null,
            'q' => ($q = trim((string) $request->query('q', ''))) !== '' ? mb_substr($q, 0, 60) : null,
            'overdue' => $request->boolean('overdue'),
        ];
    }

    /**
     * @param  array{status: string|null, q: string|null, overdue: bool}  $filters
     * @return Builder<Movement>
     */
    private function query(Request $request, array $filters)
    {
        $query = $this->movements->visibleTo($request->user());

        if ($filters['status'] !== null) {
            $query->where('movements.status', $filters['status']);
        }

        if ($filters['overdue']) {
            $query->where('movements.status', MovementStatus::InTransit->value)->whereNotNull('movements.expected_arrival_on')->where('movements.expected_arrival_on', '<', Carbon::today()->toDateString());
        }

        if ($filters['q'] !== null) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($filters['q'])).'%';
            $query->where(fn ($w) => $w->whereRaw("lower(movements.reference) like ? escape '\\'", [$like])
                ->orWhereIn('movements.id', MovementItem::query()->whereIn('asset_id', Asset::query()->whereRaw("lower(asset_number) like ? escape '\\'", [$like])->select('id'))->select('movement_id')));
        }

        return $query;
    }

    /**
     * @return array{0: list<int>, 1: list<string>} the assets named, and the names that are not in the register
     */
    private function resolve(string $text): array
    {
        $tokens = collect(preg_split('/[\s,;]+/', trim($text)) ?: [])->map(fn ($t) => trim((string) $t))->filter()->unique()->values();
        $ids = [];
        $unknown = [];

        foreach ($tokens as $token) {
            $key = mb_strtolower($token);
            $id = Asset::query()->where(fn ($q) => $q->whereRaw('lower(asset_number) = ?', [$key])->orWhereRaw('lower(barcode) = ?', [$key]))->value('id');

            if ($id === null) {
                $unknown[] = $token;
            } else {
                $ids[] = (int) $id;
            }
        }

        return [array_values(array_unique($ids)), $unknown];
    }

    /** @return array<string, array<int, string>> */
    private function options(): array
    {
        return ['departments' => RegisterOptions::departments(), 'costCentres' => RegisterOptions::costCentres(), 'locations' => RegisterOptions::locations(), 'custodians' => RegisterOptions::custodians()];
    }
}
