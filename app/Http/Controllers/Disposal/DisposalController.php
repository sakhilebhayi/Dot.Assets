<?php

declare(strict_types=1);

namespace App\Http\Controllers\Disposal;

use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\Disposal;
use App\Models\RegisterDocument;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Disposal\DisposalRefused;
use App\Services\Disposal\Disposals;
use App\Services\Media\MediaRefused;
use App\Services\Media\RegisterDocuments;
use App\Services\Register\AssetRegister;
use App\Services\Register\Settings;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DisposalController extends Controller
{
    public function __construct(private readonly Disposals $disposals, private readonly RegisterDocuments $documents, private readonly Settings $settings) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Disposal::class);

        $filters = $this->filters($request);
        $rows = $this->query($request, $filters)->with(['asset:id,asset_number,description', 'requester:id,name'])->orderByDesc('disposals.id')->paginate((int) config('assets.per_page'))->withQueryString();
        $totals = (clone $this->query($request, $filters))->where('disposals.status', DisposalStatus::Completed->value)->toBase()
            ->selectRaw('count(*) as n, coalesce(sum(proceeds_cents), 0) as proceeds, coalesce(sum(carrying_value_cents), 0) as carrying, coalesce(sum(gain_loss_cents), 0) as gain')->first();

        return view('disposals.index', [
            'rows' => $rows, 'filters' => $filters, 'statuses' => DisposalStatus::cases(), 'methods' => DisposalMethod::cases(), 'totals' => $totals,
            'canRequest' => $request->user()->can('create', Disposal::class), 'canExport' => $request->user()->can('export', Disposal::class),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Disposal::class);

        $asset = $request->query('asset') ? Asset::query()->find((int) $request->query('asset')) : null;

        return view('disposals.create', ['asset' => $asset, 'methods' => DisposalMethod::cases(), 'needsFinance' => $this->settings->peek()->disposal_needs_finance]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Disposal::class);

        $data = $request->validate([
            'asset' => ['required', 'string', 'max:80'], 'method' => ['required', Rule::enum(DisposalMethod::class)], 'reason' => ['required', 'string', 'max:500'],
            'disposal_on' => ['required', 'date_format:Y-m-d'], 'proceeds' => ['nullable', 'string', 'max:20'], 'recipient' => ['nullable', 'string', 'max:160'],
        ]);

        $key = mb_strtolower(trim($data['asset']));
        $asset = Asset::query()->where(fn ($q) => $q->whereRaw('lower(asset_number) = ?', [$key])->orWhereRaw('lower(barcode) = ?', [$key]))->first();

        if ($asset === null) {
            return back()->withInput()->withErrors(['asset' => 'That asset number is not in the register.']);
        }

        if (($data['proceeds'] ?? '') !== '' && Cents::parse($data['proceeds']) === null) {
            return back()->withInput()->withErrors(['proceeds' => 'Enter the proceeds as an amount, for example 1500 or 1 500,00.']);
        }

        try {
            $disposal = $this->disposals->request($request->user(), $asset, DisposalMethod::from($data['method']), $data['reason'], $data['disposal_on'], $data['proceeds'] ?? null, $data['recipient'] ?? null);
        } catch (DisposalRefused|ApprovalRefused $e) {
            return back()->withInput()->withErrors(['asset' => $e->getMessage()]);
        }

        return redirect()->route('disposals.show', $disposal)->with('status', 'Requested. Someone else has to approve it before the asset is disposed of.');
    }

    public function show(Request $request, Disposal $disposal): View
    {
        Gate::authorize('view', $disposal);

        $user = $request->user();
        $disposal->load(['asset', 'requester:id,name', 'assetDecider:id,name', 'financeDecider:id,name', 'completer:id,name', 'exception']);
        $history = AuditEntry::query()->where('subject_type', 'disposal')->where('subject_id', $disposal->getKey())->with('actor:id,name')->orderBy('id')->get();
        $documents = RegisterDocument::query()->where('subject_type', 'disposal')->where('subject_id', $disposal->getKey())->with('uploader:id,name')->orderBy('id')->get();
        $status = $disposal->status;
        $mine = $disposal->requested_by === $user->getKey();

        return view('disposals.show', [
            'disposal' => $disposal, 'history' => $history, 'documents' => $documents,
            'can' => [
                'decideAsset' => $status === DisposalStatus::Requested && ! $mine && $user->can('decideAsset', $disposal),
                'decideFinance' => $status === DisposalStatus::AssetApproved && ! $mine && $disposal->asset_decided_by !== $user->getKey() && $user->can('decideFinance', $disposal),
                'complete' => $status === DisposalStatus::Approved && $user->can('complete', $disposal),
                'cancel' => $status->isOpen() && $user->can('cancel', $disposal), 'attach' => $status->isOpen() && $user->can('attach', $disposal),
            ],
        ]);
    }

    public function decideAsset(Request $request, Disposal $disposal): RedirectResponse
    {
        Gate::authorize('decideAsset', $disposal);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->disposals->decideAsset($request->user(), $disposal, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (DisposalRefused|ApprovalRefused $e) {
            return back()->withErrors(['disposal' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'approve' ? 'Approved for the asset side.' : 'Rejected.');
    }

    public function decideFinance(Request $request, Disposal $disposal): RedirectResponse
    {
        Gate::authorize('decideFinance', $disposal);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->disposals->decideFinance($request->user(), $disposal, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (DisposalRefused|ApprovalRefused $e) {
            return back()->withErrors(['disposal' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'approve' ? 'Approved for finance. It can be carried out now.' : 'Rejected.');
    }

    public function complete(Request $request, Disposal $disposal): RedirectResponse
    {
        Gate::authorize('complete', $disposal);

        try {
            $this->disposals->complete($request->user(), $disposal);
        } catch (DisposalRefused|ApprovalRefused $e) {
            return back()->withErrors(['disposal' => $e->getMessage()]);
        }

        return back()->with('status', 'Recorded. The asset is disposed of.');
    }

    public function cancel(Request $request, Disposal $disposal): RedirectResponse
    {
        Gate::authorize('cancel', $disposal);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);

        try {
            $this->disposals->cancel($request->user(), $disposal, $data['note']);
        } catch (DisposalRefused $e) {
            return back()->withErrors(['disposal' => $e->getMessage()]);
        }

        return back()->with('status', 'Cancelled.');
    }

    public function attach(Request $request, Disposal $disposal): RedirectResponse
    {
        Gate::authorize('attach', $disposal);
        $request->validate(['document' => ['required', 'file']]);

        try {
            $this->documents->store($request->user(), 'disposal', $disposal, $request->file('document'));
        } catch (MediaRefused $e) {
            return back()->withErrors(['document' => $e->getMessage()]);
        }

        return back()->with('status', 'Attached.');
    }

    public function document(RegisterDocument $document): Response
    {
        abort_unless($document->subject_type === 'disposal', 404);
        $disposal = Disposal::query()->findOrFail($document->subject_id);
        Gate::authorize('view', $disposal);

        $bytes = $this->documents->contents($document);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => $document->mime, 'Content-Disposition' => 'attachment; filename="'.addcslashes($document->original_name, '"\\').'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function export(Request $request, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', Disposal::class);

        $filters = $this->filters($request);
        $limit = (int) config('assets.export_limit');
        $audit->record('disposal.exported', ['subject_type' => 'disposal_register', 'after' => ['filters' => $filters]]);

        return response()->streamDownload(function () use ($request, $filters, $register, $limit): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Reference', 'Status', 'Asset number', 'Asset', 'Method', 'Date', 'Proceeds', 'Carrying value', 'Gain or loss', 'Buyer or recipient', 'Why', 'Requested by', 'Approved by (asset)', 'Approved by (finance)', 'Carried out by', 'Reconciliation case']);
            $written = 0;

            foreach ($this->query($request, $filters)->with(['asset:id,asset_number,description', 'requester:id,name', 'assetDecider:id,name', 'financeDecider:id,name', 'completer:id,name', 'exception'])->orderBy('disposals.id')->lazyById(200, 'disposals.id', 'id') as $d) {
                if ($written++ >= $limit) {
                    break;
                }

                fputcsv($out, array_map([$register, 'guard'], [
                    $d->reference, $d->status->label(), (string) $d->asset?->asset_number, (string) $d->asset?->description, $d->method->label(), $d->disposal_on->toDateString(), Cents::plain($d->proceeds_cents),
                    $d->carrying_value_cents === null ? '' : Cents::plain($d->carrying_value_cents), $d->gain_loss_cents === null ? '' : ($d->gain_loss_cents < 0 ? '-' : '').Cents::plain(abs($d->gain_loss_cents)),
                    (string) $d->recipient, $d->reason, (string) $d->requester?->name, (string) $d->assetDecider?->name, (string) $d->financeDecider?->name, (string) $d->completer?->name, (string) $d->exception?->reference(),
                ]));
            }

            fclose($out);
        }, 'disposals-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array{status: string|null, method: string|null, q: string|null} */
    private function filters(Request $request): array
    {
        $status = $request->query('status');
        $method = $request->query('method');

        return [
            'status' => is_string($status) && DisposalStatus::tryFrom($status) ? $status : null,
            'method' => is_string($method) && DisposalMethod::tryFrom($method) ? $method : null,
            'q' => ($q = trim((string) $request->query('q', ''))) !== '' ? mb_substr($q, 0, 60) : null,
        ];
    }

    /**
     * @param  array{status: string|null, method: string|null, q: string|null}  $filters
     * @return Builder<Disposal>
     */
    private function query(Request $request, array $filters)
    {
        $query = $this->disposals->visibleTo($request->user());

        if ($filters['status'] !== null) {
            $query->where('disposals.status', $filters['status']);
        }

        if ($filters['method'] !== null) {
            $query->where('disposals.method', $filters['method']);
        }

        if ($filters['q'] !== null) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($filters['q'])).'%';
            $query->where(fn ($w) => $w->whereRaw("lower(disposals.reference) like ? escape '\\'", [$like])->orWhereIn('disposals.asset_id', Asset::query()->whereRaw("lower(asset_number) like ? escape '\\'", [$like])->select('id')));
        }

        return $query;
    }
}
