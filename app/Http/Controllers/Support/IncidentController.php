<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Enums\IncidentStatus;
use App\Enums\SupportKind;
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\Incident;
use App\Models\SupportCall;
use App\Services\Support\Incidents;
use App\Services\Support\SupportRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Major incidents (spec section 22). */
class IncidentController extends Controller
{
    public function __construct(private readonly Incidents $incidents) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Incident::class);
        $status = (string) $request->query('status', 'open');
        $incidents = Incident::query()->withCount('calls')->when($status === 'open', fn ($q) => $q->whereIn('status', ['open', 'mitigated']))->when($status === 'finished', fn ($q) => $q->whereIn('status', ['resolved', 'closed']))
            ->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();

        return view('support.incidents.index', ['incidents' => $incidents, 'status' => in_array($status, ['open', 'finished', 'all'], true) ? $status : 'open', 'canManage' => $request->user()->can('manage', Incident::class)]);
    }

    public function show(Request $request, Incident $incident): View
    {
        Gate::authorize('view', $incident);
        $incident->load('declarer:id,name');
        $history = AuditEntry::query()->where('subject_type', 'incident')->where('subject_id', $incident->getKey())->with('actor:id,name')->orderBy('id')->get();
        $manage = $request->user()->can('manage', $incident);

        return view('support.incidents.show', [
            'incident' => $incident, 'calls' => $incident->calls()->with(['requester:id,name', 'assignee:id,name'])->orderBy('id')->get(), 'updates' => $incident->updates()->with('author:id,name')->orderBy('id')->get(),
            'history' => $history, 'manage' => $manage, 'next' => $manage ? $incident->status->transitions() : [],
            'candidates' => $manage && $incident->status->isOpen() ? SupportCall::query()->where('kind', SupportKind::Incident->value)->whereNull('incident_id')->whereIn('status', ['new', 'assigned', 'in_progress', 'escalated', 'pending_requester', 'pending_vendor'])->orderByDesc('id')->limit(50)->get(['id', 'reference', 'title']) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Incident::class);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'severity' => ['required', 'integer', 'between:1,3'], 'summary' => ['nullable', 'string', 'max:5000'], 'impact' => ['nullable', 'string', 'max:2000'], 'calls' => ['nullable', 'string', 'max:500']]);
        $references = collect(preg_split('/[\s,;]+/', (string) ($data['calls'] ?? '')) ?: [])->map(fn ($r) => strtoupper(trim((string) $r)))->filter()->unique()->take(50)->values();
        $found = $references->isEmpty() ? collect() : SupportCall::query()->whereIn('reference', $references)->get(['id', 'reference']);

        if ($found->count() !== $references->count()) {
            return back()->withInput()->withErrors(['calls' => 'These calls were not found: '.$references->diff($found->pluck('reference'))->implode(', ').'.']);
        }

        try {
            $incident = $this->incidents->declare($request->user(), $data['title'], (int) $data['severity'], $data['summary'] ?? null, $data['impact'] ?? null, $found->pluck('id')->all());
        } catch (SupportRefused $e) {
            return back()->withInput()->withErrors(['incident' => $e->getMessage()]);
        }

        return redirect()->route('incidents.show', $incident)->with('status', "Declared as {$incident->reference}.");
    }

    public function update(Request $request, Incident $incident): RedirectResponse
    {
        Gate::authorize('manage', $incident);
        $data = $request->validate(['audience' => ['required', Rule::in(['internal', 'stakeholders'])], 'body' => ['required', 'string', 'max:5000']]);

        return $this->run(fn () => $this->incidents->update($incident, $request->user(), $data['audience'], $data['body']), $incident, 'Logged.');
    }

    public function status(Request $request, Incident $incident): RedirectResponse
    {
        Gate::authorize('manage', $incident);
        $data = $request->validate(['status' => ['required', Rule::enum(IncidentStatus::class)], 'note' => ['nullable', 'string', 'max:1000']]);

        return $this->run(fn () => $this->incidents->transition($incident, $request->user(), IncidentStatus::from($data['status']), $data['note'] ?? null), $incident, 'Status changed.');
    }

    public function link(Request $request, Incident $incident): RedirectResponse
    {
        Gate::authorize('manage', $incident);
        $data = $request->validate(['reference' => ['required', 'string', 'max:20']]);
        $call = SupportCall::query()->where('reference', strtoupper(trim($data['reference'])))->first();

        if ($call === null) {
            return back()->withErrors(['reference' => 'There is no call with that reference.']);
        }

        return $this->run(fn () => $this->incidents->link($incident, $call, $request->user()), $incident, 'Linked.');
    }

    public function unlink(Request $request, Incident $incident, SupportCall $call): RedirectResponse
    {
        Gate::authorize('manage', $incident);
        $this->incidents->unlink($incident, $call, $request->user());

        return redirect()->route('incidents.show', $incident)->with('status', 'Removed.');
    }

    public function review(Request $request, Incident $incident): RedirectResponse
    {
        Gate::authorize('manage', $incident);
        $data = $request->validate(['summary' => ['required', 'string', 'max:5000'], 'cause' => ['required', 'string', 'max:5000'], 'went_well' => ['nullable', 'string', 'max:5000'], 'improvements' => ['required', 'string', 'max:5000']]);

        return $this->run(fn () => $this->incidents->completeReview($incident, $request->user(), $data), $incident, 'The review is recorded.');
    }

    /** @param  callable(): mixed  $action */
    private function run(callable $action, Incident $incident, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (SupportRefused $e) {
            return redirect()->route('incidents.show', $incident)->withErrors(['incident' => $e->getMessage()]);
        }

        return redirect()->route('incidents.show', $incident)->with('status', $done);
    }
}
