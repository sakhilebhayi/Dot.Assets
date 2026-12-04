<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\ProblemStatus;
use App\Enums\SupportEventKind;
use App\Enums\SupportKind;
use App\Models\Problem;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Problems and known errors (spec section 23): the cause behind one or more incidents. A problem is raised, investigated, becomes a known error once its cause and a
 * workaround are written down, is resolved with a permanent fix and is closed once the fix and what prevents it happening again are recorded and every call it
 * caused is finished. A known error's workaround is shown on each call linked to it.
 */
class Problems
{
    /** The text fields a person writes on a problem. */
    public const FIELDS = ['impact', 'root_cause', 'workaround', 'permanent_fix', 'preventative_action', 'resolution'];

    public function __construct(private readonly SupportNumbers $numbers, private readonly SupportCalls $calls, private readonly SupportNotices $notices, private readonly AuditLog $audit) {}

    /**
     * @param  list<int>  $callIds
     *
     * @throws SupportRefused
     */
    public function create(User $actor, string $title, string $statement, ?string $impact, array $callIds = []): Problem
    {
        $title = trim($title);
        $statement = trim($statement);

        if ($title === '' || $statement === '') {
            throw new SupportRefused('A problem needs a title and a statement of what is going wrong.');
        }

        return DB::transaction(function () use ($actor, $title, $statement, $impact, $callIds): Problem {
            $problem = Problem::query()->create([
                'reference' => $this->numbers->next(SupportNumbers::PROBLEM), 'title' => $title, 'statement' => $statement, 'status' => ProblemStatus::Open,
                'impact' => $impact !== null && trim($impact) !== '' ? trim($impact) : null, 'created_by' => $actor->getKey(), 'owner_id' => $actor->getKey(),
            ]);

            foreach (array_unique(array_map('intval', $callIds)) as $id) {
                $this->linkInside($problem, SupportCall::query()->lockForUpdate()->findOrFail($id), $actor);
            }

            $this->audit->record('problem.created', ['subject' => $problem, 'actor' => $actor, 'after' => ['reference' => $problem->reference, 'calls' => count($callIds)]]);

            return $problem;
        });
    }

    /**
     * @param  array<string, string|null>  $fields  only the keys in FIELDS are read
     *
     * @throws SupportRefused
     */
    public function write(Problem $problem, User $actor, array $fields): Problem
    {
        return DB::transaction(function () use ($problem, $actor, $fields): Problem {
            $locked = Problem::query()->lockForUpdate()->findOrFail($problem->getKey());

            if ($locked->status === ProblemStatus::Closed) {
                throw new SupportRefused('A closed problem cannot be changed.');
            }

            $before = [];
            $after = [];

            foreach (self::FIELDS as $field) {
                if (! array_key_exists($field, $fields)) {
                    continue;
                }

                $new = trim((string) $fields[$field]);
                $new = $new === '' ? null : $new;

                if ($new !== $locked->{$field}) {
                    $before[$field] = $locked->{$field} !== null;
                    $after[$field] = $new !== null;
                    $locked->{$field} = $new;
                }
            }

            if ($after !== []) {
                $locked->save();
                $this->audit->record('problem.updated', ['subject' => $locked, 'actor' => $actor, 'before' => $before, 'after' => ['reference' => $locked->reference, 'fields' => array_keys($after)]]);
            }

            return $locked->refresh();
        });
    }

    /** @throws SupportRefused */
    public function owner(Problem $problem, User $actor, User $owner): Problem
    {
        $problem->forceFill(['owner_id' => $owner->getKey()])->save();
        $this->audit->record('problem.owner_changed', ['subject' => $problem, 'actor' => $actor, 'after' => ['owner_id' => $owner->getKey(), 'reference' => $problem->reference]]);

        if ($owner->getKey() !== $actor->getKey()) {
            $this->notices->to([$owner], 'problem.owner', 'A problem was given to you', "{$problem->reference}: {$problem->title}", route('problems.show', $problem), $actor->getKey());
        }

        return $problem;
    }

    /** @throws SupportRefused */
    public function transition(Problem $problem, User $actor, ProblemStatus $next): Problem
    {
        return DB::transaction(function () use ($problem, $actor, $next): Problem {
            $locked = Problem::query()->lockForUpdate()->findOrFail($problem->getKey());

            if (! in_array($next, $locked->status->transitions(), true)) {
                throw new SupportRefused('A problem that is '.strtolower($locked->status->label()).' cannot become '.strtolower($next->label()).'.');
            }

            $this->requirements($locked, $next);

            $before = $locked->status;
            $now = CarbonImmutable::now();
            $locked->status = $next;

            match ($next) {
                ProblemStatus::KnownError => $locked->known_error_at ??= $now,
                ProblemStatus::Resolved => $locked->resolved_at = $now,
                ProblemStatus::Closed => $locked->closed_at = $now,
                default => $locked->forceFill(['resolved_at' => null]),
            };

            $locked->save();
            $this->audit->record('problem.status', ['subject' => $locked, 'actor' => $actor, 'before' => ['status' => $before->value], 'after' => ['status' => $next->value, 'reference' => $locked->reference]]);

            return $locked->refresh();
        });
    }

    /** @throws SupportRefused */
    public function link(Problem $problem, SupportCall $call, User $actor): void
    {
        if ($problem->status === ProblemStatus::Closed) {
            throw new SupportRefused('A closed problem cannot take more calls.');
        }

        DB::transaction(fn () => $this->linkInside($problem, SupportCall::query()->lockForUpdate()->findOrFail($call->getKey()), $actor));
    }

    public function unlink(Problem $problem, SupportCall $call, User $actor): void
    {
        DB::transaction(function () use ($problem, $call, $actor): void {
            $locked = SupportCall::query()->lockForUpdate()->findOrFail($call->getKey());

            if ($locked->problem_id !== $problem->getKey()) {
                return;
            }

            $locked->forceFill(['problem_id' => null])->save();
            $this->calls->event($locked, SupportEventKind::Linked, $actor, "Removed from problem {$problem->reference}.", 'internal');
            $this->audit->record('problem.call_unlinked', ['subject' => $problem, 'actor' => $actor, 'after' => ['call' => $locked->reference]]);
        });
    }

    /** @throws SupportRefused */
    private function requirements(Problem $problem, ProblemStatus $next): void
    {
        if ($next === ProblemStatus::KnownError && (blank($problem->root_cause) || blank($problem->workaround))) {
            throw new SupportRefused('A known error needs its root cause and a workaround written down first.');
        }

        if ($next === ProblemStatus::Resolved && (blank($problem->resolution) || blank($problem->permanent_fix))) {
            throw new SupportRefused('Write the resolution and the permanent fix before resolving the problem.');
        }

        if ($next === ProblemStatus::Closed) {
            if (blank($problem->preventative_action)) {
                throw new SupportRefused('Write what will stop this happening again before closing the problem.');
            }

            if ($problem->calls()->whereNotIn('status', ['resolved', 'closed', 'cancelled'])->exists()) {
                throw new SupportRefused('Some calls linked to this problem are still open. Finish or unlink them first.');
            }
        }
    }

    private function linkInside(Problem $problem, SupportCall $call, User $actor): void
    {
        if ($call->kind !== SupportKind::Incident) {
            throw new SupportRefused("{$call->reference} is not an incident call, so it cannot be linked to a problem.");
        }

        if ($call->problem_id === $problem->getKey()) {
            return;
        }

        $call->forceFill(['problem_id' => $problem->getKey()])->save();
        $this->calls->event($call, SupportEventKind::Linked, $actor, "Linked to problem {$problem->reference}: {$problem->title}.", 'public');
        $this->audit->record('problem.call_linked', ['subject' => $problem, 'actor' => $actor, 'after' => ['call' => $call->reference]]);
    }
}
