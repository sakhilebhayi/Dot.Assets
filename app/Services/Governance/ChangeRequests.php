<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\ChangeOutcome;
use App\Enums\ChangeStatus;
use App\Enums\ChangeType;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\ChangeApproval;
use App\Models\ChangeRequest;
use App\Models\Problem;
use App\Models\RoleAssignment;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Support\SupportNotices;
use App\Services\Support\SupportNumbers;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Change management (spec section 24). A request is written, assessed (risk, impact, a plan to undo it), submitted and decided by the approvers its type needs:
 * a standard change is pre-approved, a normal one needs several different people, an emergency one needs one and is reviewed after. An approved change is
 * scheduled in a window (refused when it overlaps another change on the same assets), carried out, reviewed and closed. Every step is one audited transaction.
 */
class ChangeRequests
{
    /** The text a person writes on a change. */
    public const FIELDS = ['title', 'description', 'risk_assessment', 'impact_assessment', 'backout_plan', 'test_plan'];

    public function __construct(
        private readonly SupportNumbers $numbers, private readonly ApprovalGuard $guard, private readonly AccessResolver $access, private readonly ChangeConflicts $conflicts,
        private readonly GovernanceDefaults $defaults, private readonly SupportNotices $notices, private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  title, description, type, risk, impact and optionally the assessments, the plans and the window
     * @param  list<int>  $assetIds
     * @param  list<int>  $callIds
     * @param  list<int>  $problemIds
     *
     * @throws GovernanceRefused
     */
    public function create(User $actor, array $data, array $assetIds = [], array $callIds = [], array $problemIds = []): ChangeRequest
    {
        $title = trim((string) ($data['title'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));

        if ($title === '' || $description === '') {
            throw new GovernanceRefused('A change needs a title and a description of what will change.');
        }

        $type = $data['type'] instanceof ChangeType ? $data['type'] : (ChangeType::tryFrom((string) ($data['type'] ?? '')) ?? throw new GovernanceRefused('Choose the type of change.'));

        return DB::transaction(function () use ($actor, $data, $title, $description, $type, $assetIds, $callIds, $problemIds): ChangeRequest {
            $change = ChangeRequest::query()->create([
                'reference' => $this->numbers->next(SupportNumbers::CHANGE), 'title' => $title, 'description' => $description, 'type' => $type, 'status' => ChangeStatus::Draft,
                'risk' => $this->level($data['risk'] ?? 2), 'impact' => $this->level($data['impact'] ?? 2), 'requester_id' => $actor->getKey(),
                'risk_assessment' => $this->text($data['risk_assessment'] ?? null), 'impact_assessment' => $this->text($data['impact_assessment'] ?? null),
                'backout_plan' => $this->text($data['backout_plan'] ?? null), 'test_plan' => $this->text($data['test_plan'] ?? null),
                'window_start' => $data['window_start'] ?? null, 'window_end' => $data['window_end'] ?? null,
            ]);

            $this->assertWindow($change);
            $this->syncLinks($change, $assetIds, $callIds, $problemIds);
            $this->audit->record('change.created', ['subject' => $change, 'actor' => $actor, 'after' => ['reference' => $change->reference, 'type' => $type->value, 'assets' => count($assetIds)]]);

            return $change;
        });
    }

    /**
     * Only a draft can be edited; to change a submitted request, withdraw it first.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>|null  $assetIds  null leaves the links as they are
     * @param  list<int>|null  $callIds
     * @param  list<int>|null  $problemIds
     *
     * @throws GovernanceRefused
     */
    public function update(ChangeRequest $change, User $actor, array $data, ?array $assetIds = null, ?array $callIds = null, ?array $problemIds = null): ChangeRequest
    {
        return DB::transaction(function () use ($change, $actor, $data, $assetIds, $callIds, $problemIds): ChangeRequest {
            $locked = $this->lock($change);

            if ($locked->status !== ChangeStatus::Draft) {
                throw new GovernanceRefused('Only a draft can be edited. Withdraw the request to change it.');
            }

            $before = [];

            foreach (self::FIELDS as $field) {
                if (array_key_exists($field, $data)) {
                    $new = $field === 'title' || $field === 'description' ? trim((string) $data[$field]) : $this->text($data[$field]);

                    if (in_array($field, ['title', 'description'], true) && $new === '') {
                        throw new GovernanceRefused('A change needs a title and a description of what will change.');
                    }

                    if ($new !== $locked->{$field}) {
                        $before[$field] = true;
                        $locked->{$field} = $new;
                    }
                }
            }

            foreach (['risk', 'impact'] as $scale) {
                if (array_key_exists($scale, $data) && $this->level($data[$scale]) !== $locked->{$scale}) {
                    $before[$scale] = $locked->{$scale};
                    $locked->{$scale} = $this->level($data[$scale]);
                }
            }

            if (array_key_exists('type', $data) && ($type = ChangeType::tryFrom((string) $data['type'])) !== null && $type !== $locked->type) {
                $before['type'] = $locked->type->value;
                $locked->type = $type;
            }

            foreach (['window_start', 'window_end'] as $edge) {
                if (array_key_exists($edge, $data) && (string) $data[$edge] !== (string) $locked->{$edge}) {
                    $before[$edge] = true;
                    $locked->{$edge} = $data[$edge];
                }
            }

            $this->assertWindow($locked);

            if ($before !== []) {
                $locked->save();
            }

            if ($assetIds !== null || $callIds !== null || $problemIds !== null) {
                $this->syncLinks($locked, $assetIds, $callIds, $problemIds);
                $before['links'] = true;
            }

            if ($before !== []) {
                $this->audit->record('change.updated', ['subject' => $locked, 'actor' => $actor, 'before' => $before, 'after' => ['reference' => $locked->reference, 'fields' => array_keys($before)]]);
            }

            return $locked->refresh();
        });
    }

    /** @throws GovernanceRefused */
    public function submit(ChangeRequest $change, User $actor): ChangeRequest
    {
        return DB::transaction(function () use ($change, $actor): ChangeRequest {
            $locked = $this->lock($change);
            $this->assertMove($locked, ChangeStatus::Submitted);
            $this->assertComplete($locked);

            $policy = $this->defaults->policy($locked->type);
            $locked->forceFill(['approvals_required' => $policy->approvals_required, 'approval_round' => $locked->approval_round + 1, 'submitted_at' => CarbonImmutable::now(), 'status' => ChangeStatus::Submitted])->save();
            $this->audit->record('change.submitted', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference, 'approvals_required' => $policy->approvals_required, 'round' => $locked->approval_round]]);

            if ($policy->approvals_required === 0) {
                $locked->forceFill(['status' => ChangeStatus::Approved, 'approved_at' => CarbonImmutable::now()])->save();
                $this->audit->record('change.approved', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference, 'by' => 'pre-approved standard change'], 'approval_status' => 'approved']);

                return $locked->refresh();
            }

            $this->notices->to($this->approvers($locked), 'change.submitted', 'A change is waiting for your decision', "{$locked->reference}: {$locked->title}", route('changes.show', $locked), $actor->getKey());

            return $locked->refresh();
        });
    }

    /**
     * @throws GovernanceRefused
     */
    public function decide(ChangeRequest $change, User $approver, bool $approve, ?string $comment): ChangeRequest
    {
        $comment = $comment !== null && trim($comment) !== '' ? trim($comment) : null;

        if (! $approve && $comment === null) {
            throw new GovernanceRefused('Say why you are rejecting it, so the requester knows what to change.');
        }

        return DB::transaction(function () use ($change, $approver, $approve, $comment): ChangeRequest {
            $locked = $this->lock($change);

            if ($locked->status !== ChangeStatus::Submitted) {
                throw new GovernanceRefused('This change is not waiting for a decision.');
            }

            try {
                $this->guard->assertDifferentPeople($locked->requester_id, $approver->getKey(), 'change request');
            } catch (ApprovalRefused $e) {
                throw new GovernanceRefused($e->getMessage());
            }

            if (! $this->mayApprove($approver, $locked->type)) {
                throw new GovernanceRefused('You are not one of the people who approve '.strtolower($locked->type->label()).' changes.');
            }

            $already = ChangeApproval::query()->where('change_request_id', $locked->getKey())->where('round', $locked->approval_round)->where('approver_id', $approver->getKey())->exists();

            if ($already) {
                throw new GovernanceRefused('You have already decided this change.');
            }

            ChangeApproval::query()->create([
                'change_request_id' => $locked->getKey(), 'approver_id' => $approver->getKey(), 'decision' => $approve ? 'approved' : 'rejected',
                'round' => $locked->approval_round, 'comment' => $comment, 'decided_at' => CarbonImmutable::now(),
            ]);

            if (! $approve) {
                $locked->forceFill(['status' => ChangeStatus::Rejected])->save();
                $this->audit->record('change.rejected', ['subject' => $locked, 'actor' => $approver, 'reason' => $comment, 'after' => ['reference' => $locked->reference], 'approval_status' => 'rejected']);
                $this->notices->to([$locked->requester], 'change.rejected', 'Your change was rejected', "{$locked->reference}: {$comment}", route('changes.show', $locked), $approver->getKey());

                return $locked->refresh();
            }

            $count = ChangeApproval::query()->where('change_request_id', $locked->getKey())->where('round', $locked->approval_round)->where('decision', 'approved')->count();
            $this->audit->record('change.approval_given', ['subject' => $locked, 'actor' => $approver, 'reason' => $comment, 'after' => ['reference' => $locked->reference, 'approvals' => $count, 'of' => $locked->approvals_required]]);

            if ($count >= $locked->approvals_required) {
                $locked->forceFill(['status' => ChangeStatus::Approved, 'approved_at' => CarbonImmutable::now()])->save();
                $this->audit->record('change.approved', ['subject' => $locked, 'actor' => $approver, 'after' => ['reference' => $locked->reference, 'approvals' => $count], 'approval_status' => 'approved']);
                $this->notices->to([$locked->requester], 'change.approved', 'Your change was approved', "{$locked->reference}: {$locked->title}", route('changes.show', $locked), $approver->getKey());
            }

            return $locked->refresh();
        });
    }

    /** The requester takes a change back to a draft (from waiting for approval, or after it was rejected). The approvals given so far no longer count. */
    public function withdraw(ChangeRequest $change, User $actor): ChangeRequest
    {
        return $this->move($change, $actor, ChangeStatus::Draft, 'change.withdrawn');
    }

    /** @throws GovernanceRefused */
    public function schedule(ChangeRequest $change, User $actor, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): ChangeRequest
    {
        return DB::transaction(function () use ($change, $actor, $start, $end): ChangeRequest {
            $locked = $this->lock($change);
            $this->assertMove($locked, ChangeStatus::Scheduled);

            if ($start !== null) {
                $locked->window_start = $start;
            }

            if ($end !== null) {
                $locked->window_end = $end;
            }

            if ($locked->window_start === null || $locked->window_end === null) {
                throw new GovernanceRefused('Give the change a window (when it starts and ends) before it is scheduled.');
            }

            $this->assertWindow($locked);
            $clashes = $this->conflicts->for($locked);

            if ($clashes->isNotEmpty() && $locked->type !== ChangeType::Emergency) {
                throw new GovernanceRefused('This window overlaps '.$clashes->pluck('reference')->take(5)->implode(', ').' on the same assets. Choose another time, or schedule an emergency change.');
            }

            $locked->forceFill(['status' => ChangeStatus::Scheduled])->save();
            $this->audit->record('change.scheduled', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference, 'start' => $locked->window_start->toIso8601String(), 'end' => $locked->window_end->toIso8601String(), 'overridden_conflicts' => $clashes->pluck('reference')->all()]]);

            return $locked->refresh();
        });
    }

    public function unschedule(ChangeRequest $change, User $actor): ChangeRequest
    {
        return $this->move($change, $actor, ChangeStatus::Approved, 'change.unscheduled');
    }

    public function start(ChangeRequest $change, User $actor): ChangeRequest
    {
        return $this->move($change, $actor, ChangeStatus::InProgress, 'change.started', ['implementer_id' => $actor->getKey(), 'started_at' => CarbonImmutable::now()]);
    }

    public function implemented(ChangeRequest $change, User $actor): ChangeRequest
    {
        return $this->move($change, $actor, ChangeStatus::Implemented, 'change.implemented', ['implemented_at' => CarbonImmutable::now()]);
    }

    /** @throws GovernanceRefused */
    public function review(ChangeRequest $change, User $actor, ChangeOutcome $outcome, string $notes): ChangeRequest
    {
        $notes = trim($notes);

        if ($notes === '') {
            throw new GovernanceRefused('Write what you found in the review: what went well, what did not, and what to do differently.');
        }

        return $this->move($change, $actor, ChangeStatus::Reviewed, 'change.reviewed', ['outcome' => $outcome, 'review_notes' => $notes, 'reviewed_by' => $actor->getKey(), 'reviewed_at' => CarbonImmutable::now()], ['outcome' => $outcome->value]);
    }

    public function close(ChangeRequest $change, User $actor): ChangeRequest
    {
        return $this->move($change, $actor, ChangeStatus::Closed, 'change.closed', ['closed_at' => CarbonImmutable::now()]);
    }

    /** @throws GovernanceRefused */
    public function cancel(ChangeRequest $change, User $actor, string $reason): ChangeRequest
    {
        if (trim($reason) === '') {
            throw new GovernanceRefused('Say why the change is being cancelled.');
        }

        return $this->move($change, $actor, ChangeStatus::Cancelled, 'change.cancelled', [], [], trim($reason));
    }

    /** A rejected change goes back to a draft to be reworked. */
    public function rework(ChangeRequest $change, User $actor): ChangeRequest
    {
        return $this->move($change, $actor, ChangeStatus::Draft, 'change.reworked');
    }

    /**
     * The people asked to decide a change: everyone holding a role its approver set names (and the administrators), except the requester.
     *
     * @return Collection<int, User>
     */
    public function approvers(ChangeRequest $change): Collection
    {
        $roles = array_merge($this->defaults->policy($change->type)->approver_roles, [Role::SystemAdministrator->value]);
        $ids = RoleAssignment::query()->whereIn('role', $roles)->pluck('user_id')->unique()->reject(fn ($id) => (int) $id === $change->requester_id);

        return User::query()->whereIn('id', $ids)->get()->filter(fn (User $u) => $this->mayApprove($u, $change->type))->values();
    }

    /** Does the person hold the approve permission AND a role this type's approver set names? */
    public function mayApprove(User $user, ChangeType $type): bool
    {
        if (! $this->access->can($user, Permission::ChangesApprove)) {
            return false;
        }

        $roles = $this->defaults->policy($type)->approver_roles;

        return $this->access->assignments($user)->contains(fn (RoleAssignment $a) => $a->role === Role::SystemAdministrator || in_array($a->role->value, $roles, true));
    }

    /** @return Collection<int, ChangeApproval> the decisions of the current round */
    public function decisions(ChangeRequest $change): Collection
    {
        return ChangeApproval::query()->where('change_request_id', $change->getKey())->where('round', max(1, $change->approval_round))->with('approver:id,name')->orderBy('id')->get();
    }

    /**
     * @param  array<string, mixed>  $set
     * @param  array<string, mixed>  $after
     *
     * @throws GovernanceRefused
     */
    private function move(ChangeRequest $change, User $actor, ChangeStatus $next, string $action, array $set = [], array $after = [], ?string $reason = null): ChangeRequest
    {
        return DB::transaction(function () use ($change, $actor, $next, $action, $set, $after, $reason): ChangeRequest {
            $locked = $this->lock($change);
            $before = $locked->status;
            $this->assertMove($locked, $next);

            if ($next === ChangeStatus::Closed && $locked->release_id !== null && $locked->release?->status->isOpen()) {
                throw new GovernanceRefused('This change is part of a release that has not gone live yet.');
            }

            $locked->forceFill(['status' => $next] + $set)->save();
            $this->audit->record($action, ['subject' => $locked, 'actor' => $actor, 'reason' => $reason, 'before' => ['status' => $before->value], 'after' => ['reference' => $locked->reference, 'status' => $next->value] + $after]);

            return $locked->refresh();
        });
    }

    /** @throws GovernanceRefused */
    private function assertMove(ChangeRequest $change, ChangeStatus $next): void
    {
        if (! in_array($next, $change->status->transitions(), true)) {
            throw new GovernanceRefused('A change that is '.strtolower($change->status->label()).' cannot become '.strtolower($next->label()).'.');
        }
    }

    /** @throws GovernanceRefused */
    private function assertComplete(ChangeRequest $change): void
    {
        $missing = [];

        foreach (['risk_assessment' => 'the risk assessment', 'impact_assessment' => 'the impact assessment', 'backout_plan' => 'a plan to undo it'] as $field => $label) {
            if (blank($change->{$field})) {
                $missing[] = $label;
            }
        }

        if ($change->window_start === null || $change->window_end === null) {
            $missing[] = 'the window (when it starts and ends)';
        }

        if (! $change->assets()->exists()) {
            $missing[] = 'at least one asset it touches';
        }

        if ($missing !== []) {
            throw new GovernanceRefused('Before it is submitted, write '.implode(', ', $missing).'.');
        }
    }

    /** @throws GovernanceRefused */
    private function assertWindow(ChangeRequest $change): void
    {
        if ($change->window_start !== null && $change->window_end !== null && $change->window_end->lessThanOrEqualTo($change->window_start)) {
            throw new GovernanceRefused('The window must end after it starts.');
        }

        if (($change->window_start === null) !== ($change->window_end === null)) {
            throw new GovernanceRefused('Give both the start and the end of the window, or neither.');
        }
    }

    /**
     * @param  list<int>|null  $assetIds
     * @param  list<int>|null  $callIds
     * @param  list<int>|null  $problemIds
     */
    private function syncLinks(ChangeRequest $change, ?array $assetIds, ?array $callIds, ?array $problemIds): void
    {
        if ($assetIds !== null) {
            $change->assets()->sync($this->scoped(Asset::query(), $assetIds, 'assets.id'));
        }

        if ($callIds !== null) {
            $change->calls()->sync($this->scoped(SupportCall::query(), $callIds, 'support_calls.id'));
        }

        if ($problemIds !== null) {
            $change->problems()->sync($this->scoped(Problem::query(), $problemIds, 'problems.id'));
        }
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $ids
     * @return array<int, array<string, int>>
     */
    private function scoped($query, array $ids, string $column): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = $ids === [] ? [] : $query->whereIn($column, $ids)->pluck($column)->map(fn ($id) => (int) $id)->all();

        if (count($found) !== count($ids)) {
            throw new GovernanceRefused('Some of the assets, calls or problems named were not found.');
        }

        $rows = [];

        foreach ($found as $id) {
            $rows[$id] = ['organisation_id' => CurrentOrganisation::id()];
        }

        return $rows;
    }

    private function lock(ChangeRequest $change): ChangeRequest
    {
        return ChangeRequest::query()->lockForUpdate()->findOrFail($change->getKey());
    }

    private function level(mixed $value): int
    {
        return min(3, max(1, (int) $value));
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
