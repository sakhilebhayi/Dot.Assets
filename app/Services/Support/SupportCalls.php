<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\Permission;
use App\Enums\SupportCategory;
use App\Enums\SupportEventKind;
use App\Enums\SupportKind;
use App\Enums\SupportPriority;
use App\Enums\SupportStatus;
use App\Models\Asset;
use App\Models\Department;
use App\Models\Location;
use App\Models\SupportCall;
use App\Models\SupportCallEvent;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Media\MediaRefused;
use App\Services\Media\RegisterDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Support calls (spec sections 18, 19 and 22): logging, assigning, working, waiting, escalating, resolving, confirming, reopening and cancelling, one method each.
 *
 * Every method takes the call's row under a lock, checks the move against SupportStatus::transitions(), writes the change, the call's own history line and an audit
 * entry in ONE transaction, and tells people only after it has committed. Who may do an action is the policy's business (SupportCallPolicy); what the rules allow
 * is this class's, and it throws SupportRefused with a reason a person can read. The call keeps its reference through escalation and reopening.
 */
class SupportCalls
{
    public function __construct(
        private readonly SupportNumbers $numbers,
        private readonly Sla $sla,
        private readonly SupportLines $lines,
        private readonly SupportNotices $notices,
        private readonly AuditLog $audit,
        private readonly AccessResolver $access,
        private readonly RegisterDocuments $documents,
    ) {}

    /** Calls this person may see: every call for support staff and auditors with a whole-company role, otherwise the ones they logged (and, narrowed, the ones about assets they cover). */
    public function visibleTo(User $user): Builder
    {
        $query = SupportCall::query();

        if (! $this->access->can($user, Permission::SupportView)) {
            return $query->where('support_calls.requester_id', $user->getKey());
        }

        // A role narrowed to a department sees the calls it logged and the calls about assets it covers, never another department's.
        if (! $this->access->canAcrossOrganisation($user, Permission::SupportView)) {
            return $query->where(fn (Builder $w) => $w->where('support_calls.requester_id', $user->getKey())
                ->orWhere(fn (Builder $in) => $this->access->limitLinkedRecords($in, $user, Permission::SupportView, 'support_call_assets', 'support_call_id')));
        }

        return $query;
    }

    /**
     * @param  array{kind: string, category: string, title: string, description: string, impact: int, urgency: int, department_id?: int|null, location_id?: int|null, asset_ids?: list<int>}  $data
     *
     * @throws SupportRefused
     */
    public function create(User $requester, array $data): SupportCall
    {
        $kind = SupportKind::tryFrom($data['kind']) ?? throw new SupportRefused('Choose what kind of call this is.');
        $category = SupportCategory::tryFrom($data['category']) ?? throw new SupportRefused('Choose a category.');
        $impact = (int) $data['impact'];
        $urgency = (int) $data['urgency'];

        if ($impact < 1 || $impact > 3 || $urgency < 1 || $urgency > 3) {
            throw new SupportRefused('Say how many people are affected and how urgent it is.');
        }

        $title = trim($data['title']);
        $description = trim($data['description']);

        if ($title === '' || $description === '') {
            throw new SupportRefused('A call needs a short title and a description.');
        }

        $assetIds = array_values(array_unique(array_map('intval', $data['asset_ids'] ?? [])));
        $assets = $this->visibleAssets($requester, $assetIds);

        if (count($assets) !== count($assetIds)) {
            throw new SupportRefused('One of the assets you named is not one you can see.');
        }

        $departmentId = $data['department_id'] ?? null;
        $locationId = $data['location_id'] ?? null;

        if ($departmentId !== null && ! Department::query()->whereKey($departmentId)->exists()) {
            throw new SupportRefused('That department is not in this organisation.');
        }

        if ($locationId !== null && ! Location::query()->whereKey($locationId)->exists()) {
            throw new SupportRefused('That location is not in this organisation.');
        }

        $call = DB::transaction(function () use ($requester, $kind, $category, $title, $description, $impact, $urgency, $departmentId, $locationId, $assets): SupportCall {
            $now = CarbonImmutable::now();
            $priority = SupportPriority::fromMatrix($impact, $urgency);
            $policy = $this->sla->policyFor($requester->getKey());

            $call = new SupportCall([
                'reference' => $this->numbers->next(SupportNumbers::CALL), 'kind' => $kind, 'category' => $category, 'title' => $title, 'description' => $description,
                'requester_id' => $requester->getKey(), 'department_id' => $departmentId, 'location_id' => $locationId, 'impact' => $impact, 'urgency' => $urgency,
                'priority' => $priority, 'status' => SupportStatus::New, 'line' => 1,
            ]);
            $this->sla->start($call, $policy, $now);
            $call->save();

            if ($assets !== []) {
                $call->assets()->attach(collect($assets)->mapWithKeys(fn (Asset $a) => [$a->getKey() => ['organisation_id' => $call->organisation_id]])->all());
            }

            $this->event($call, SupportEventKind::Created, $requester, null, 'public', ['priority' => $priority->value, 'kind' => $kind->value]);
            $this->audit->record('support.call.created', ['subject' => $call, 'actor' => $requester, 'after' => [
                'reference' => $call->reference, 'kind' => $kind->value, 'priority' => $priority->value, 'impact' => $impact, 'urgency' => $urgency, 'assets' => count($assets),
            ]]);

            return $call;
        });

        $this->notices->call($this->lines->staffOf(1), 'support.new', 'New support call', $call, "{$call->reference}: {$call->title} ({$call->priority->label()} priority)", $requester->getKey());

        return $call;
    }

    /** Give the call to someone who can work its line. @throws SupportRefused */
    public function assign(SupportCall $call, User $actor, User $assignee): SupportCall
    {
        $changed = $this->change($call, function (SupportCall $c) use ($actor, $assignee): void {
            $this->mustBeOpen($c);

            if (! $this->access->can($assignee, Permission::SupportWork) || ! $this->lines->canWork($assignee, $c->line)) {
                throw new SupportRefused($assignee->name.' cannot work a '.strtolower(SupportLines::label($c->line)).' call.');
            }

            $from = $c->assigned_to;
            $c->assigned_to = $assignee->getKey();

            if (in_array($c->status, [SupportStatus::New, SupportStatus::Escalated], true)) {
                $this->move($c, SupportStatus::Assigned);
            }

            $this->responded($c);
            $this->event($c, SupportEventKind::Assigned, $actor, null, 'public', ['from' => $from, 'to' => $assignee->getKey()]);
            $this->audit->record('support.call.assigned', ['subject' => $c, 'actor' => $actor, 'before' => ['assigned_to' => $from], 'after' => ['assigned_to' => $assignee->getKey(), 'reference' => $c->reference]]);
        });

        if ($assignee->getKey() !== $actor->getKey()) {
            $this->notices->call([$assignee], 'support.assigned', 'A call was given to you', $changed, "{$changed->reference}: {$changed->title}");
        }

        return $changed;
    }

    /** Start work: takes an unassigned call for the actor, or carries on with one that is theirs. @throws SupportRefused */
    public function start(SupportCall $call, User $actor): SupportCall
    {
        return $this->change($call, function (SupportCall $c) use ($actor): void {
            $this->mustBeOpen($c);

            if ($c->assigned_to !== null && $c->assigned_to !== $actor->getKey()) {
                throw new SupportRefused('This call is assigned to someone else.');
            }

            if (! $this->lines->canWork($actor, $c->line)) {
                throw new SupportRefused('This call is waiting at '.strtolower(SupportLines::label($c->line)).'; your role does not cover it.');
            }

            if ($c->assigned_to === null) {
                $c->assigned_to = $actor->getKey();
                $this->event($c, SupportEventKind::Assigned, $actor, null, 'public', ['from' => null, 'to' => $actor->getKey()]);
            }

            $this->sla->resume($c, CarbonImmutable::now());
            $this->moveWithAudit($c, SupportStatus::InProgress, $actor, 'support.call.started');
            $this->responded($c);
        });
    }

    /**
     * Stop the clock while waiting for the requester (`requester`) or a supplier (`vendor`).
     *
     * @throws SupportRefused
     */
    public function waitFor(SupportCall $call, User $actor, string $who, string $note): SupportCall
    {
        $status = $who === 'vendor' ? SupportStatus::PendingVendor : SupportStatus::PendingRequester;
        $note = trim($note);

        if ($note === '') {
            throw new SupportRefused($status === SupportStatus::PendingVendor ? 'Say what you are waiting for from the supplier.' : 'Say what you need from the requester.');
        }

        $changed = $this->change($call, function (SupportCall $c) use ($actor, $status, $note): void {
            $this->mustBeOpen($c);
            $this->move($c, $status);
            $this->sla->pause($c, CarbonImmutable::now());
            $this->responded($c);
            $this->event($c, SupportEventKind::Status, $actor, $note, 'public', ['to' => $status->value]);
            $this->audit->record('support.call.waiting', ['subject' => $c, 'actor' => $actor, 'reason' => $note, 'after' => ['status' => $status->value, 'reference' => $c->reference]]);
        });

        if ($status === SupportStatus::PendingRequester) {
            $this->notices->call([$changed->requester], 'support.waiting', 'We need something from you', $changed, "{$changed->reference}: {$note}", $actor->getKey());
        }

        return $changed;
    }

    /** Carry on after waiting. @throws SupportRefused */
    public function resume(SupportCall $call, User $actor): SupportCall
    {
        return $this->change($call, function (SupportCall $c) use ($actor): void {
            if (! $c->status->isPending()) {
                throw new SupportRefused('This call is not waiting for anything.');
            }

            $this->sla->resume($c, CarbonImmutable::now());
            $this->moveWithAudit($c, SupportStatus::InProgress, $actor, 'support.call.resumed');
        });
    }

    /** Hand the call up to the next line. It keeps its reference and its clock. @throws SupportRefused */
    public function escalate(SupportCall $call, User $actor, string $reason): SupportCall
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new SupportRefused('Say why this call needs the next line.');
        }

        $changed = $this->change($call, function (SupportCall $c) use ($actor, $reason): void {
            $this->mustBeOpen($c);

            if ($c->line >= SupportLines::MAX) {
                throw new SupportRefused('This call is already with the last line of support.');
            }

            $from = $c->line;
            $c->line = $from + 1;
            $c->escalation_count++;
            $c->escalated_at = CarbonImmutable::now();
            $this->sla->resume($c, CarbonImmutable::now());
            $c->assigned_to = null;
            $this->move($c, SupportStatus::Escalated);
            $this->responded($c);
            $this->event($c, SupportEventKind::Escalated, $actor, $reason, 'public', ['from_line' => $from, 'to_line' => $c->line]);
            $this->audit->record('support.call.escalated', ['subject' => $c, 'actor' => $actor, 'reason' => $reason, 'before' => ['line' => $from], 'after' => ['line' => $c->line, 'reference' => $c->reference]]);
        });

        $this->notices->call($this->lines->staffOf($changed->line), 'support.escalated', 'A call was escalated to you', $changed, "{$changed->reference}: {$changed->title} ({$changed->priority->label()} priority)", $actor->getKey());

        return $changed;
    }

    /** Record the fix. The requester then confirms it (or says it is not fixed). @throws SupportRefused */
    public function resolve(SupportCall $call, User $actor, string $resolution, ?string $rootCause = null): SupportCall
    {
        $resolution = trim($resolution);

        if ($resolution === '') {
            throw new SupportRefused('Say what was done to fix it.');
        }

        $changed = $this->change($call, function (SupportCall $c) use ($actor, $resolution, $rootCause): void {
            $this->mustBeOpen($c);
            $now = CarbonImmutable::now();
            $this->sla->resume($c, $now);
            $this->move($c, SupportStatus::Resolved);
            $c->assigned_to ??= $actor->getKey();
            $c->resolution = $resolution;
            $c->root_cause = ($rootCause = trim((string) $rootCause)) === '' ? $c->root_cause : $rootCause;
            $c->resolved_at = $now;
            $this->responded($c);
            $this->event($c, SupportEventKind::Status, $actor, $resolution, 'public', ['to' => SupportStatus::Resolved->value]);
            $this->audit->record('support.call.resolved', ['subject' => $c, 'actor' => $actor, 'after' => ['status' => 'resolved', 'reference' => $c->reference, 'root_cause' => $c->root_cause !== null]]);
        });

        $this->notices->call([$changed->requester], 'support.resolved', 'Your call was resolved', $changed, "{$changed->reference}: please confirm that it is fixed.", $actor->getKey());

        return $changed;
    }

    /** The requester says it is fixed. @throws SupportRefused */
    public function confirm(SupportCall $call, User $actor): SupportCall
    {
        $changed = $this->change($call, function (SupportCall $c) use ($actor): void {
            if ($c->status !== SupportStatus::Resolved) {
                throw new SupportRefused('Only a resolved call can be confirmed.');
            }

            $this->close($c, $actor, 'support.call.confirmed', 'Confirmed by the requester.');
        });

        $this->notices->call($changed->assigned_to === null ? [] : [$changed->assignee], 'support.confirmed', 'The requester confirmed the fix', $changed, "{$changed->reference} is closed.", $actor->getKey());

        return $changed;
    }

    /** Close a resolved call nobody answered (run by the evaluator after the waiting period). */
    public function autoClose(SupportCall $call): SupportCall
    {
        return $this->change($call, function (SupportCall $c): void {
            if ($c->status !== SupportStatus::Resolved) {
                throw new SupportRefused('Only a resolved call can be closed.');
            }

            $this->close($c, null, 'support.call.auto_closed', 'Closed because nobody answered after it was resolved.');
        });
    }

    /** It is not fixed: open it again (the requester after a fix or soon after closing; staff on the requester's word). @throws SupportRefused */
    public function reopen(SupportCall $call, User $actor, string $reason): SupportCall
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new SupportRefused('Say what is still wrong.');
        }

        $changed = $this->change($call, function (SupportCall $c) use ($actor, $reason): void {
            if ($c->status === SupportStatus::Closed && $c->closed_at !== null && $c->closed_at->lt(CarbonImmutable::now()->subDays((int) config('assets.support.reopen_days', 7)))) {
                throw new SupportRefused('This call was closed more than '.(int) config('assets.support.reopen_days', 7).' days ago. Log a new call and mention '.$c->reference.'.');
            }

            $this->move($c, $c->assigned_to === null ? SupportStatus::New : SupportStatus::InProgress);
            $this->sla->reopen($c, CarbonImmutable::now());
            $c->resolved_at = null;
            $c->closed_at = null;
            $c->reopen_count++;

            $this->event($c, SupportEventKind::Status, $actor, $reason, 'public', ['to' => 'reopened']);
            $this->audit->record('support.call.reopened', ['subject' => $c, 'actor' => $actor, 'reason' => $reason, 'after' => ['reference' => $c->reference, 'reopen_count' => $c->reopen_count]]);
        });

        $this->notices->call($changed->assigned_to === null ? $this->lines->staffOf($changed->line) : [$changed->assignee], 'support.reopened', 'A call was reopened', $changed, "{$changed->reference}: {$reason}", $actor->getKey());

        return $changed;
    }

    /** @throws SupportRefused */
    public function cancel(SupportCall $call, User $actor, string $reason): SupportCall
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new SupportRefused('Say why the call is cancelled.');
        }

        return $this->change($call, function (SupportCall $c) use ($actor, $reason): void {
            $this->mustBeOpen($c);
            $this->sla->resume($c, CarbonImmutable::now());
            $this->move($c, SupportStatus::Cancelled);
            $c->cancelled_at = CarbonImmutable::now();
            $this->event($c, SupportEventKind::Status, $actor, $reason, 'public', ['to' => SupportStatus::Cancelled->value]);
            $this->audit->record('support.call.cancelled', ['subject' => $c, 'actor' => $actor, 'reason' => $reason, 'after' => ['reference' => $c->reference]]);
        });
    }

    /**
     * A reply (public) or an internal note. A staff reply is the first response; the requester answering while the call waits for them puts it back in progress.
     *
     * @throws SupportRefused
     */
    public function comment(SupportCall $call, User $actor, string $body, bool $internal = false): SupportCall
    {
        $body = trim($body);

        if ($body === '') {
            throw new SupportRefused('Write something first.');
        }

        if (mb_strlen($body) > 5000) {
            throw new SupportRefused('That is too long: keep it under 5,000 characters.');
        }

        $isRequester = $call->requester_id === $actor->getKey();
        $staff = $this->access->can($actor, Permission::SupportWork);

        $changed = $this->change($call, function (SupportCall $c) use ($actor, $body, $internal, $isRequester, $staff): void {
            if ($c->status === SupportStatus::Cancelled) {
                throw new SupportRefused('This call was cancelled.');
            }

            $this->event($c, $internal ? SupportEventKind::Note : SupportEventKind::Comment, $actor, $body, $internal ? 'internal' : 'public');

            if ($internal) {
                return;
            }

            if ($staff && ! $isRequester) {
                $this->responded($c);
            }

            if ($isRequester && $c->status === SupportStatus::PendingRequester) {
                $this->sla->resume($c, CarbonImmutable::now());
                $this->move($c, SupportStatus::InProgress);
            }
        });

        if (! $internal) {
            $this->notices->call($isRequester ? ($changed->assigned_to === null ? $this->lines->staffOf($changed->line) : [$changed->assignee]) : [$changed->requester], 'support.reply', 'New reply on a call', $changed, "{$changed->reference}: {$changed->title}", $actor->getKey());
        }

        return $changed;
    }

    /** @throws SupportRefused */
    public function attach(SupportCall $call, User $actor, UploadedFile $file): void
    {
        try {
            $document = $this->documents->store($actor, 'support_call', $call, $file);
        } catch (MediaRefused $e) {
            throw new SupportRefused($e->getMessage());
        }

        $this->event($call, SupportEventKind::Attachment, $actor, $document->original_name, 'public');
    }

    /** Correct a call's priority (impact and urgency), with the clocks recounted from when it was logged. @throws SupportRefused */
    public function reprioritise(SupportCall $call, User $actor, int $impact, int $urgency, string $reason): SupportCall
    {
        if ($impact < 1 || $impact > 3 || $urgency < 1 || $urgency > 3 || trim($reason) === '') {
            throw new SupportRefused('Choose the impact and the urgency and say why they changed.');
        }

        return $this->change($call, function (SupportCall $c) use ($actor, $impact, $urgency, $reason): void {
            $this->mustBeOpen($c);
            $before = $c->priority;
            $c->impact = $impact;
            $c->urgency = $urgency;
            $c->priority = SupportPriority::fromMatrix($impact, $urgency);

            if ($c->priority !== $before && $c->sla_policy_id !== null) {
                $policy = $this->sla->policyFor($c->requester_id);
                $paused = $c->sla_paused_at;
                $this->sla->start($c, $policy, $c->created_at);
                $c->sla_paused_at = $paused;
                $c->response_warned_at = null;
                $c->response_breached_at = null;
                $c->resolution_warned_at = null;
                $c->resolution_breached_at = null;
            }

            $this->event($c, SupportEventKind::Status, $actor, $reason, 'public', ['priority' => $c->priority->value, 'from_priority' => $before->value]);
            $this->audit->record('support.call.reprioritised', ['subject' => $c, 'actor' => $actor, 'reason' => $reason, 'before' => ['priority' => $before->value], 'after' => ['priority' => $c->priority->value, 'reference' => $c->reference]]);
        });
    }

    /**
     * Run `$work` on the call's row under a lock, save, and hand back the fresh row.
     *
     * @param  callable(SupportCall): void  $work
     */
    private function change(SupportCall $call, callable $work): SupportCall
    {
        return DB::transaction(function () use ($call, $work): SupportCall {
            $locked = SupportCall::query()->lockForUpdate()->findOrFail($call->getKey());
            $work($locked);
            $locked->save();

            return $locked->refresh();
        });
    }

    private function mustBeOpen(SupportCall $call): void
    {
        if (! $call->status->isOpen()) {
            throw new SupportRefused('This call is '.strtolower($call->status->label()).'.');
        }
    }

    private function move(SupportCall $call, SupportStatus $next): void
    {
        if (! $call->status->canBecome($next)) {
            throw new SupportRefused('A call that is '.strtolower($call->status->label()).' cannot become '.strtolower($next->label()).'.');
        }

        $call->status = $next;
    }

    private function moveWithAudit(SupportCall $call, SupportStatus $next, User $actor, string $action): void
    {
        $from = $call->status;
        $this->move($call, $next);
        $this->event($call, SupportEventKind::Status, $actor, null, 'public', ['from' => $from->value, 'to' => $next->value]);
        $this->audit->record($action, ['subject' => $call, 'actor' => $actor, 'before' => ['status' => $from->value], 'after' => ['status' => $next->value, 'reference' => $call->reference]]);
    }

    private function close(SupportCall $call, ?User $actor, string $action, string $note): void
    {
        $this->move($call, SupportStatus::Closed);
        $call->closed_at = CarbonImmutable::now();
        $this->event($call, SupportEventKind::Status, $actor, $note, 'public', ['to' => SupportStatus::Closed->value]);
        $this->audit->record($action, ['subject' => $call, 'actor' => $actor, 'after' => ['status' => 'closed', 'reference' => $call->reference]]);
    }

    /** The first answer from the desk stops the response clock. */
    private function responded(SupportCall $call): void
    {
        $call->responded_at ??= CarbonImmutable::now();
    }

    /** @param  array<string, mixed>|null  $data */
    public function event(SupportCall $call, SupportEventKind $kind, ?User $actor, ?string $body, string $visibility, ?array $data = null): SupportCallEvent
    {
        return SupportCallEvent::query()->create([
            'organisation_id' => $call->organisation_id, 'support_call_id' => $call->getKey(), 'actor_id' => $actor?->getKey(), 'kind' => $kind,
            'visibility' => $visibility, 'body' => $body, 'data' => $data, 'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @return list<Asset>
     */
    private function visibleAssets(User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->access->limitAssets(Asset::query()->whereIn('assets.id', $ids), $user)->get()->all();
    }
}
