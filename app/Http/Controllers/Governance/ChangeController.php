<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Enums\ChangeOutcome;
use App\Enums\ChangeStatus;
use App\Enums\ChangeType;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\AuditEntry;
use App\Models\ChangePolicy;
use App\Models\ChangeRequest;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Governance\ChangeConflicts;
use App\Services\Governance\ChangeRequests;
use App\Services\Governance\GovernanceDefaults;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\LinkResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Change management (spec section 24). */
class ChangeController extends GovernanceController
{
    public function __construct(private readonly ChangeRequests $changes, private readonly ChangeConflicts $conflicts, private readonly LinkResolver $links, private readonly GovernanceDefaults $defaults) {}

    /**
     * @param  Builder<ChangeRequest>  $query
     * @return Builder<ChangeRequest>
     */
    private function visible(Builder $query, User $user): Builder
    {
        $access = app(AccessResolver::class);

        if ($access->canAcrossOrganisation($user, Permission::ChangesView)) {
            return $query;
        }

        // A role narrowed to a department sees the changes it asked for and the ones about assets it covers.
        return $query->where(fn (Builder $w) => $w->where('change_requests.requester_id', $user->getKey())
            ->orWhere(fn (Builder $in) => $access->limitLinkedRecords($in, $user, Permission::ChangesView, 'change_assets', 'change_request_id')));
    }

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ChangeRequest::class);
        $filter = (string) $request->query('show', 'open');
        $filter = in_array($filter, ['open', 'waiting', 'scheduled', 'finished', 'mine', 'all'], true) ? $filter : 'open';
        $type = ChangeType::tryFrom((string) $request->query('type', ''));

        $changes = $this->visible(ChangeRequest::query(), $request->user())->with('requester:id,name')
            ->when($filter === 'open', fn ($q) => $q->whereNotIn('status', ['closed', 'cancelled', 'rejected']))
            ->when($filter === 'waiting', fn ($q) => $q->where('status', 'submitted'))
            ->when($filter === 'scheduled', fn ($q) => $q->whereIn('status', ['approved', 'scheduled', 'in_progress']))
            ->when($filter === 'finished', fn ($q) => $q->whereIn('status', ['implemented', 'reviewed', 'closed']))
            ->when($filter === 'mine', fn ($q) => $q->where('requester_id', $request->user()->getKey()))
            ->when($type !== null, fn ($q) => $q->where('type', $type->value))
            ->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();

        return view('governance.changes.index', ['changes' => $changes, 'show' => $filter, 'type' => $type, 'types' => ChangeType::cases(), 'canRequest' => $request->user()->can('create', ChangeRequest::class), 'tz' => $this->timezone()]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', ChangeRequest::class);

        return view('governance.changes.form', ['change' => null, 'types' => ChangeType::cases(), 'levels' => ChangeRequest::LEVELS, 'assets' => '', 'calls' => '', 'problems' => '', 'tz' => $this->timezone()]);
    }

    public function show(Request $request, ChangeRequest $change): View
    {
        Gate::authorize('view', $change);
        $user = $request->user();
        $change->load(['requester:id,name', 'implementer:id,name', 'release:id,reference,name', 'reviewer:id,name']);
        $decisions = $this->changes->decisions($change);
        $author = $user->can('author', $change);
        $decide = $change->status === ChangeStatus::Submitted && $user->can('decide', $change) && $this->changes->mayApprove($user, $change->type)
            && $change->requester_id !== $user->getKey() && ! $decisions->contains('approver_id', $user->getKey());

        return view('governance.changes.show', [
            'change' => $change, 'decisions' => $decisions, 'conflicts' => $this->conflicts->for($change), 'author' => $author, 'decide' => $decide, 'implement' => $user->can('implement', $change),
            'assets' => $change->assets()->orderBy('asset_number')->get(['assets.id', 'assets.asset_number', 'assets.description']), 'calls' => $change->calls()->get(['support_calls.id', 'support_calls.reference', 'support_calls.title']),
            'problems' => $change->problems()->get(['problems.id', 'problems.reference', 'problems.title']),
            'approvers' => in_array($change->status, [ChangeStatus::Draft, ChangeStatus::Submitted], true) ? $this->changes->approvers($change) : collect(),
            'history' => AuditEntry::query()->where('subject_type', 'change_request')->where('subject_id', $change->getKey())->with('actor:id,name')->orderBy('id')->get(),
            'outcomes' => ChangeOutcome::cases(), 'tz' => $this->timezone(), 'levels' => ChangeRequest::LEVELS,
        ]);
    }

    public function edit(Request $request, ChangeRequest $change): View|RedirectResponse
    {
        Gate::authorize('author', $change);

        if ($change->status !== ChangeStatus::Draft) {
            return redirect()->route('changes.show', $change)->withErrors(['governance' => 'Only a draft can be edited. Withdraw the request to change it.']);
        }

        $user = $request->user();

        return view('governance.changes.form', [
            'change' => $change, 'types' => ChangeType::cases(), 'levels' => ChangeRequest::LEVELS, 'tz' => $this->timezone(),
            'assets' => $this->links->numbers($change->assets()->pluck('assets.id')->all(), $user), 'calls' => $change->calls()->pluck('reference')->implode("\n"), 'problems' => $change->problems()->pluck('reference')->implode("\n"),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ChangeRequest::class);
        $data = $this->validated($request);

        try {
            [$assetIds, $callIds, $problemIds] = $this->resolve($request, $data);
            $change = $this->changes->create($request->user(), $this->payload($data), $assetIds, $callIds, $problemIds);
        } catch (GovernanceRefused $e) {
            return back()->withInput()->withErrors(['governance' => $e->getMessage()]);
        }

        return redirect()->route('changes.show', $change)->with('status', "Saved as {$change->reference}. Submit it when it is ready for a decision.");
    }

    public function update(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('author', $change);
        $data = $this->validated($request);

        try {
            [$assetIds, $callIds, $problemIds] = $this->resolve($request, $data);
            $this->changes->update($change, $request->user(), $this->payload($data), $assetIds, $callIds, $problemIds);
        } catch (GovernanceRefused $e) {
            return back()->withInput()->withErrors(['governance' => $e->getMessage()]);
        }

        return redirect()->route('changes.show', $change)->with('status', 'Saved.');
    }

    public function submit(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('author', $change);

        return $this->run(fn () => $this->changes->submit($change, $request->user()), 'Submitted for a decision.');
    }

    public function withdraw(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('author', $change);

        return $this->run(fn () => $this->changes->withdraw($change, $request->user()), 'Taken back to a draft.');
    }

    public function rework(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('author', $change);

        return $this->run(fn () => $this->changes->rework($change, $request->user()), 'Back to a draft, to be reworked.');
    }

    public function cancel(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('author', $change);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->run(fn () => $this->changes->cancel($change, $request->user(), $data['reason']), 'Cancelled.');
    }

    public function decide(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('decide', $change);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'comment' => ['nullable', 'string', 'max:2000']]);

        return $this->run(fn () => $this->changes->decide($change, $request->user(), $data['decision'] === 'approve', $data['comment'] ?? null), $data['decision'] === 'approve' ? 'Your approval is recorded.' : 'Rejected.');
    }

    public function schedule(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('implement', $change);
        $data = $request->validate(['window_start' => ['nullable', 'string', 'max:40'], 'window_end' => ['nullable', 'string', 'max:40']]);

        return $this->run(fn () => $this->changes->schedule($change, $request->user(), $this->instant($data['window_start'] ?? null), $this->instant($data['window_end'] ?? null)), 'Scheduled.');
    }

    public function unschedule(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('implement', $change);

        return $this->run(fn () => $this->changes->unschedule($change, $request->user()), 'Taken off the schedule.');
    }

    public function start(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('implement', $change);

        return $this->run(fn () => $this->changes->start($change, $request->user()), 'Started. You are carrying it out.');
    }

    public function implemented(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('implement', $change);

        return $this->run(fn () => $this->changes->implemented($change, $request->user()), 'Marked as carried out.');
    }

    public function review(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('implement', $change);
        $data = $request->validate(['outcome' => ['required', Rule::enum(ChangeOutcome::class)], 'notes' => ['required', 'string', 'max:5000']]);

        return $this->run(fn () => $this->changes->review($change, $request->user(), ChangeOutcome::from($data['outcome']), $data['notes']), 'The review is recorded.');
    }

    public function close(Request $request, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('implement', $change);

        return $this->run(fn () => $this->changes->close($change, $request->user()), 'Closed.');
    }

    public function policies(Request $request): View
    {
        Gate::authorize('configure', ChangeRequest::class);
        $this->defaults->ensure();

        return view('governance.changes.policies', ['policies' => ChangePolicy::query()->orderBy('id')->get(), 'roles' => Role::cases()]);
    }

    public function savePolicy(Request $request, ChangePolicy $policy): RedirectResponse
    {
        Gate::authorize('configure', ChangeRequest::class);
        $data = $request->validate(['approvals_required' => ['required', 'integer', 'between:0,5'], 'roles' => ['nullable', 'array'], 'roles.*' => [Rule::enum(Role::class)]]);
        $roles = array_values(array_unique($data['roles'] ?? []));

        if ((int) $data['approvals_required'] > 0 && $roles === []) {
            return back()->withErrors(['governance' => 'Choose at least one role to approve this type of change, or set the approvals needed to none.']);
        }

        $before = ['approvals_required' => $policy->approvals_required, 'roles' => $policy->approver_roles];
        $policy->forceFill(['approvals_required' => (int) $data['approvals_required'], 'approver_roles' => $roles])->save();
        app(AuditLog::class)->record('change.policy_set', ['subject' => $policy, 'actor' => $request->user(), 'before' => $before, 'after' => ['type' => $policy->type->value, 'approvals_required' => $policy->approvals_required, 'roles' => $roles]]);

        return back()->with('status', 'Saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:200'], 'description' => ['required', 'string', 'max:5000'], 'type' => ['required', Rule::enum(ChangeType::class)],
            'risk' => ['required', 'integer', 'between:1,3'], 'impact' => ['required', 'integer', 'between:1,3'],
            'risk_assessment' => ['nullable', 'string', 'max:5000'], 'impact_assessment' => ['nullable', 'string', 'max:5000'], 'backout_plan' => ['nullable', 'string', 'max:5000'], 'test_plan' => ['nullable', 'string', 'max:5000'],
            'window_start' => ['nullable', 'string', 'max:40'], 'window_end' => ['nullable', 'string', 'max:40'],
            'assets' => ['nullable', 'string', 'max:5000'], 'calls' => ['nullable', 'string', 'max:2000'], 'problems' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function payload(array $data): array
    {
        return array_merge($data, ['window_start' => $this->instant($data['window_start'] ?? null), 'window_end' => $this->instant($data['window_end'] ?? null)]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: list<int>, 1: list<int>, 2: list<int>}
     *
     * @throws GovernanceRefused
     */
    private function resolve(Request $request, array $data): array
    {
        [$assetIds, $unknownAssets] = $this->links->assets((string) ($data['assets'] ?? ''), $request->user());
        [$callIds, $unknownCalls] = $this->links->calls((string) ($data['calls'] ?? ''));
        [$problemIds, $unknownProblems] = $this->links->problems((string) ($data['problems'] ?? ''));
        $unknown = array_merge($unknownAssets, $unknownCalls, $unknownProblems);

        if ($unknown !== []) {
            throw new GovernanceRefused('These were not found, or you cannot see them: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ' and '.(count($unknown) - 10).' more' : '').'.');
        }

        return [$assetIds, $callIds, $problemIds];
    }
}
