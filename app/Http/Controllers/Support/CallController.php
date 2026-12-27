<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Enums\Permission;
use App\Enums\SupportCategory;
use App\Enums\SupportKind;
use App\Enums\SupportPriority;
use App\Enums\SupportStatus;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\RegisterDocument;
use App\Models\SupportCall;
use App\Models\SupportCallEvent;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Media\RegisterDocuments;
use App\Services\Register\AssetRegister;
use App\Services\Support\Sla;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportLines;
use App\Services\Support\SupportRefused;
use App\Support\RegisterOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The support calls (spec sections 18 to 22). Gates check the person; SupportCalls checks the rules and writes. */
class CallController extends Controller
{
    private const OPEN_FILTERS = ['open', 'all', 'resolved', 'closed'];

    public function __construct(
        private readonly SupportCalls $calls,
        private readonly Sla $sla,
        private readonly SupportLines $lines,
        private readonly AccessResolver $access,
        private readonly RegisterDocuments $documents,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SupportCall::class);

        $user = $request->user();
        $staff = $this->access->can($user, Permission::SupportView);
        $filters = $this->filters($request);
        $now = now();
        $calls = $this->query($user, $filters)->with(['requester:id,name', 'assignee:id,name'])
            ->when($filters['scope'] === 'open', fn (Builder $q) => $q->orderByRaw('resolution_due_at is null')->orderBy('resolution_due_at')->orderBy('support_calls.id'), fn (Builder $q) => $q->orderByDesc('support_calls.id'))
            ->paginate((int) config('assets.per_page'))->withQueryString();

        return view('support.index', [
            'calls' => $calls, 'filters' => $filters, 'staff' => $staff, 'sla' => $calls->getCollection()->mapWithKeys(fn (SupportCall $c) => [$c->getKey() => $this->sla->quick($c, $now)]),
            'kinds' => SupportKind::cases(), 'priorities' => SupportPriority::cases(), 'statuses' => SupportStatus::cases(),
            'canCreate' => $user->can('create', SupportCall::class), 'canExport' => $user->can('export', SupportCall::class),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', SupportCall::class);

        return view('support.create', [
            'kinds' => SupportKind::cases(), 'categories' => SupportCategory::cases(), 'departments' => RegisterOptions::departments(), 'locations' => RegisterOptions::locations(),
            'prefill' => collect((array) $request->query('asset', []))->map(fn ($id) => (int) $id)->filter()->take(20)->all(),
            'numbers' => $this->numbersFor(collect((array) $request->query('asset', []))->map(fn ($id) => (int) $id)->filter()->take(20)->all(), $request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', SupportCall::class);

        $data = $request->validate([
            'kind' => ['required', Rule::enum(SupportKind::class)], 'category' => ['required', Rule::enum(SupportCategory::class)],
            'title' => ['required', 'string', 'max:200'], 'description' => ['required', 'string', 'max:5000'],
            'impact' => ['required', 'integer', 'between:1,3'], 'urgency' => ['required', 'integer', 'between:1,3'],
            'department_id' => ['nullable', 'integer'], 'location_id' => ['nullable', 'integer'], 'assets' => ['nullable', 'string', 'max:5000'],
        ]);

        [$ids, $unknown] = $this->resolveAssets((string) ($data['assets'] ?? ''), $request->user());

        if ($unknown !== []) {
            return back()->withInput()->withErrors(['assets' => 'These are not assets you can see: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ' and '.(count($unknown) - 10).' more' : '').'.']);
        }

        try {
            $call = $this->calls->create($request->user(), [
                'kind' => $data['kind'], 'category' => $data['category'], 'title' => $data['title'], 'description' => $data['description'], 'impact' => (int) $data['impact'], 'urgency' => (int) $data['urgency'],
                'department_id' => isset($data['department_id']) ? (int) $data['department_id'] : null, 'location_id' => isset($data['location_id']) ? (int) $data['location_id'] : null, 'asset_ids' => $ids,
            ]);
        } catch (SupportRefused $e) {
            return back()->withInput()->withErrors(['call' => $e->getMessage()]);
        }

        return redirect()->route('support.show', $call)->with('status', "Logged as {$call->reference}. You can follow it here.");
    }

    public function show(Request $request, SupportCall $call): View
    {
        Gate::authorize('view', $call);

        $user = $request->user();
        $internal = $user->can('viewInternal', SupportCall::class);
        $call->load(['requester:id,name', 'assignee:id,name', 'department:id,name', 'location', 'problem', 'incident', 'assets:id,asset_number,description', 'policy']);
        $events = SupportCallEvent::query()->where('support_call_id', $call->getKey())->when(! $internal, fn (Builder $q) => $q->where('visibility', 'public'))->with('actor:id,name')->orderBy('id')->get();
        $documents = RegisterDocument::query()->where('subject_type', 'support_call')->where('subject_id', $call->getKey())->with('uploader:id,name')->orderBy('id')->get();
        $open = $call->status->isOpen();
        $isRequester = $call->requester_id === $user->getKey();

        return view('support.show', [
            'call' => $call, 'events' => $events, 'documents' => $documents, 'internal' => $internal, 'isRequester' => $isRequester,
            'clocks' => $this->sla->state($call), 'knownError' => $call->problem?->isKnownError() ? $call->problem : null,
            'assignable' => $user->can('assign', $call) && $open ? $this->lines->assignable($call->line) : collect(),
            'can' => [
                'work' => $open && $user->can('work', $call), 'escalate' => $open && $user->can('escalate', $call), 'note' => $user->can('note', $call), 'reply' => $call->status !== SupportStatus::Cancelled && $user->can('reply', $call),
                'confirm' => $user->can('confirm', $call), 'reopen' => $user->can('reopen', $call), 'cancel' => $user->can('cancel', $call), 'priority' => $open && $user->can('work', $call),
                'attach' => $call->status !== SupportStatus::Cancelled && $user->can('reply', $call),
            ],
        ]);
    }

    public function comment(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('reply', $call);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        return $this->run(fn () => $this->calls->comment($call, $request->user(), $data['body']), $call, 'Sent.');
    }

    public function note(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('note', $call);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);

        return $this->run(fn () => $this->calls->comment($call, $request->user(), $data['body'], true), $call, 'Note added. The requester cannot see it.');
    }

    public function attach(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('reply', $call);
        $request->validate(['document' => ['required', 'file']]);

        return $this->run(fn () => $this->calls->attach($call, $request->user(), $request->file('document')), $call, 'Attached.');
    }

    public function document(RegisterDocument $document): Response
    {
        abort_unless($document->subject_type === 'support_call', 404);
        $call = SupportCall::query()->findOrFail($document->subject_id);
        Gate::authorize('view', $call);

        $bytes = $this->documents->contents($document);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => $document->mime, 'Content-Disposition' => 'attachment; filename="'.addcslashes($document->original_name, '"\\').'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function start(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('work', $call);

        return $this->run(fn () => $this->calls->start($call, $request->user()), $call, 'You are working on it.');
    }

    public function assign(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('assign', $call);
        $data = $request->validate(['assignee_id' => ['required', 'integer']]);
        $assignee = $this->lines->assignable($call->line)->firstWhere('id', (int) $data['assignee_id']);

        if (! $assignee instanceof User) {
            return back()->withErrors(['call' => 'That person cannot work this call.']);
        }

        return $this->run(fn () => $this->calls->assign($call, $request->user(), $assignee), $call, "Given to {$assignee->name}.");
    }

    public function wait(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('work', $call);
        $data = $request->validate(['who' => ['required', Rule::in(['requester', 'vendor'])], 'note' => ['required', 'string', 'max:1000']]);

        return $this->run(fn () => $this->calls->waitFor($call, $request->user(), $data['who'], $data['note']), $call, 'The service-level clock is stopped while it waits.');
    }

    public function resume(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('work', $call);

        return $this->run(fn () => $this->calls->resume($call, $request->user()), $call, 'Back in progress.');
    }

    public function escalate(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('escalate', $call);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->run(fn () => $this->calls->escalate($call, $request->user(), $data['reason']), $call, 'Escalated. It keeps its reference and its clock.');
    }

    public function resolve(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('work', $call);
        $data = $request->validate(['resolution' => ['required', 'string', 'max:5000'], 'root_cause' => ['nullable', 'string', 'max:2000']]);

        return $this->run(fn () => $this->calls->resolve($call, $request->user(), $data['resolution'], $data['root_cause'] ?? null), $call, 'Resolved. The requester is asked to confirm.');
    }

    public function confirm(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('confirm', $call);

        return $this->run(fn () => $this->calls->confirm($call, $request->user()), $call, 'Thank you. The call is closed.');
    }

    public function reopen(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('reopen', $call);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->run(fn () => $this->calls->reopen($call, $request->user(), $data['reason']), $call, 'Reopened.');
    }

    public function cancel(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('cancel', $call);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->run(fn () => $this->calls->cancel($call, $request->user(), $data['reason']), $call, 'Cancelled.');
    }

    public function priority(Request $request, SupportCall $call): RedirectResponse
    {
        Gate::authorize('work', $call);
        $data = $request->validate(['impact' => ['required', 'integer', 'between:1,3'], 'urgency' => ['required', 'integer', 'between:1,3'], 'reason' => ['required', 'string', 'max:500']]);

        return $this->run(fn () => $this->calls->reprioritise($call, $request->user(), (int) $data['impact'], (int) $data['urgency'], $data['reason']), $call, 'Priority changed. The targets are counted again from when the call was logged.');
    }

    public function export(Request $request, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', SupportCall::class);

        $filters = $this->filters($request);
        $limit = (int) config('assets.export_limit');
        $audit->record('support.exported', ['subject_type' => 'support_register', 'after' => ['filters' => $filters]]);

        return response()->streamDownload(function () use ($request, $filters, $register, $limit): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Reference', 'Kind', 'Category', 'Title', 'Priority', 'Impact', 'Urgency', 'Status', 'Line', 'Requester', 'Assigned to', 'Logged', 'Responded', 'Response due', 'Resolved', 'Resolution due', 'Escalations', 'Reopened']);
            $written = 0;

            foreach ($this->query($request->user(), $filters)->with(['requester:id,name', 'assignee:id,name'])->orderBy('support_calls.id')->lazyById(200, 'support_calls.id', 'id') as $c) {
                if ($written++ >= $limit) {
                    break;
                }

                fputcsv($out, array_map([$register, 'guard'], [
                    $c->reference, $c->kind->label(), $c->category->label(), $c->title, $c->priority->label(), (string) $c->impact, (string) $c->urgency, $c->status->label(), (string) $c->line,
                    (string) $c->requester?->name, (string) $c->assignee?->name, $c->created_at->toDateTimeString(), (string) $c->responded_at?->toDateTimeString(), (string) $c->response_due_at?->toDateTimeString(),
                    (string) $c->resolved_at?->toDateTimeString(), (string) $c->resolution_due_at?->toDateTimeString(), (string) $c->escalation_count, (string) $c->reopen_count,
                ]));
            }

            fclose($out);
        }, 'support-calls-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @param  callable(): mixed  $action */
    private function run(callable $action, SupportCall $call, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (SupportRefused $e) {
            return redirect()->route('support.show', $call)->withErrors(['call' => $e->getMessage()]);
        }

        return redirect()->route('support.show', $call)->with('status', $done);
    }

    /** @return array{q: string, scope: string, kind: string, priority: string, line: string, mine: bool, unassigned: bool, sla: string} */
    private function filters(Request $request): array
    {
        $scope = (string) $request->query('scope', 'open');

        return [
            'q' => trim((string) $request->query('q', '')), 'scope' => in_array($scope, self::OPEN_FILTERS, true) ? $scope : 'open',
            'kind' => (string) SupportKind::tryFrom((string) $request->query('kind', ''))?->value, 'priority' => (string) SupportPriority::tryFrom((string) $request->query('priority', ''))?->value,
            'line' => in_array((string) $request->query('line', ''), ['1', '2', '3'], true) ? (string) $request->query('line') : '',
            'mine' => $request->boolean('mine'), 'unassigned' => $request->boolean('unassigned'), 'sla' => in_array($request->query('sla'), ['breached', 'warning'], true) ? (string) $request->query('sla') : '',
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return Builder<SupportCall>
     */
    private function query(User $user, array $f): Builder
    {
        $open = array_map(fn (SupportStatus $s) => $s->value, array_filter(SupportStatus::cases(), fn (SupportStatus $s) => $s->isOpen()));
        $now = now();

        return $this->calls->visibleTo($user)
            ->when($f['scope'] === 'open', fn (Builder $q) => $q->whereIn('support_calls.status', $open))
            ->when($f['scope'] === 'resolved', fn (Builder $q) => $q->where('support_calls.status', SupportStatus::Resolved->value))
            ->when($f['scope'] === 'closed', fn (Builder $q) => $q->whereIn('support_calls.status', [SupportStatus::Closed->value, SupportStatus::Cancelled->value]))
            ->when($f['q'] !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('support_calls.reference', 'like', '%'.addcslashes($f['q'], '%_\\').'%')->orWhere('support_calls.title', 'like', '%'.addcslashes($f['q'], '%_\\').'%')))
            ->when($f['kind'] !== '', fn (Builder $q) => $q->where('support_calls.kind', $f['kind']))
            ->when($f['priority'] !== '', fn (Builder $q) => $q->where('support_calls.priority', $f['priority']))
            ->when($f['line'] !== '', fn (Builder $q) => $q->where('support_calls.line', (int) $f['line']))
            ->when($f['mine'], fn (Builder $q) => $q->where('support_calls.assigned_to', $user->getKey()))
            ->when($f['unassigned'], fn (Builder $q) => $q->whereNull('support_calls.assigned_to'))
            ->when($f['sla'] === 'breached', fn (Builder $q) => $q->whereIn('support_calls.status', $open)->whereNull('sla_paused_at')->where('resolution_due_at', '<', $now))
            ->when($f['sla'] === 'warning', fn (Builder $q) => $q->whereIn('support_calls.status', $open)->whereNull('sla_paused_at')->where('resolution_due_at', '>=', $now)->where('resolution_warn_at', '<=', $now));
    }

    /**
     * @return array{0: list<int>, 1: list<string>}
     */
    private function resolveAssets(string $text, User $user): array
    {
        $codes = collect(preg_split('/[\s,;]+/', $text) ?: [])->map(fn ($c) => trim((string) $c))->filter()->unique()->take(50)->values();

        if ($codes->isEmpty()) {
            return [[], []];
        }

        $found = $this->access->limitAssets(Asset::query()->where(fn (Builder $q) => $q->whereIn('assets.asset_number', $codes)->orWhereIn('assets.barcode', $codes)), $user)->get(['assets.id', 'assets.asset_number', 'assets.barcode']);
        $matched = $found->flatMap(fn (Asset $a) => [$a->asset_number, $a->barcode])->filter()->all();

        return [$found->pluck('id')->map(fn ($id) => (int) $id)->all(), $codes->reject(fn ($c) => in_array($c, $matched, true))->values()->all()];
    }

    /** @param  list<int>  $ids */
    private function numbersFor(array $ids, User $user): string
    {
        return $ids === [] ? '' : $this->access->limitAssets(Asset::query()->whereIn('assets.id', $ids), $user)->orderBy('assets.asset_number')->pluck('assets.asset_number')->implode("\n");
    }
}
