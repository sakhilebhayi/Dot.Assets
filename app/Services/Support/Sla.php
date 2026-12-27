<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\SlaPolicy;
use App\Models\SupportCall;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The service-level engine (spec sections 20 and 21). A call gets the service level of its requester (Executive service when the requester holds the Executive
 * role, otherwise the default), and from the priority's targets four instants: when it must be answered, when a warning is due for that, when it must be fixed and
 * when a warning is due for that. They are counted in WORKING minutes of the organisation's calendar, from the moment the call was logged.
 *
 * Waiting for the requester or a supplier stops the resolution clock: when it starts again, the resolution instants move on by the working minutes the wait lasted
 * (a wait that fell entirely outside support hours moves nothing). A call that is reopened gets a fresh resolution target counted from the reopening. Escalation
 * changes nothing: the clock keeps running.
 *
 * Colours (spec section 21): green is inside the target, amber is past the warning share of it, red is missed. `state()` is what every page and the evaluator use.
 */
class Sla
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const BREACHED = 'breached';

    public const MET = 'met';

    public const MISSED = 'missed';

    public const PAUSED = 'paused';

    public const NONE = 'none';

    public function __construct(private readonly SupportDefaults $defaults) {}

    /** The service level a call from this person gets. */
    public function policyFor(int $requesterId): SlaPolicy
    {
        $this->defaults->ensure();

        $executive = RoleAssignment::query()->where('user_id', $requesterId)->get()->contains(fn (RoleAssignment $a) => $a->role === Role::Executive);
        $policies = SlaPolicy::query()->with('targets')->orderBy('id')->get();

        return ($executive ? $policies->firstWhere('for_executives', true) : null) ?? $policies->firstWhere('is_default', true) ?? $policies->firstOrFail();
    }

    /** Set the four instants from the call's priority, counting from `$from` (when it was logged). */
    public function start(SupportCall $call, SlaPolicy $policy, CarbonInterface $from): void
    {
        $target = $policy->target($call->priority);
        $calendar = $this->defaults->calendar($policy->continuous);

        $call->sla_policy_id = $policy->id;

        if ($target === null) {
            return;
        }

        $call->response_due_at = $calendar->addMinutes($from, $target->response_minutes);
        $call->response_warn_at = $calendar->addMinutes($from, $this->share($target->response_minutes, $policy->warning_percent));
        $this->setResolution($call, $policy, $from);
    }

    /** The resolution clock stops. */
    public function pause(SupportCall $call, CarbonInterface $at): void
    {
        $call->sla_paused_at ??= $at;
    }

    /** The resolution clock starts again, later by the working minutes it was stopped for. */
    public function resume(SupportCall $call, CarbonInterface $at): void
    {
        if ($call->sla_paused_at === null) {
            return;
        }

        $policy = $this->policyOf($call);
        $calendar = $this->defaults->calendar($policy?->continuous);
        $lost = $calendar->minutesBetween($call->sla_paused_at, $at);

        if ($lost > 0) {
            foreach (['resolution_due_at', 'resolution_warn_at'] as $column) {
                if ($call->{$column} !== null) {
                    $call->{$column} = $calendar->addMinutes($call->{$column}, $lost);
                }
            }
        }

        $call->sla_paused_at = null;
    }

    /** A resolved call is opened again: a fresh resolution target from now; the response (already given) is not asked for again. */
    public function reopen(SupportCall $call, CarbonInterface $at): void
    {
        $policy = $this->policyOf($call);

        if ($policy !== null) {
            $this->setResolution($call, $policy, $at);
        }

        $call->sla_paused_at = null;
        $call->resolution_warned_at = null;
        $call->resolution_breached_at = null;
    }

    /**
     * Where the two clocks stand at `$now`.
     *
     * @return array{response: array{state: string, minutes: int|null}, resolution: array{state: string, minutes: int|null}}
     */
    public function state(SupportCall $call, ?CarbonInterface $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $calendar = $this->defaults->calendar($this->policyOf($call)?->continuous);

        return [
            'response' => $this->clock($calendar, $call->response_due_at, $call->response_warn_at, $call->responded_at, null, $now),
            'resolution' => $this->clock($calendar, $call->resolution_due_at, $call->resolution_warn_at, $call->resolved_at ?? $call->cancelled_at, $call->sla_paused_at, $now),
        ];
    }

    /**
     * Only the state of each clock, with no calendar lookups: what a list of calls shows.
     *
     * @return array{response: string, resolution: string}
     */
    public function quick(SupportCall $call, ?CarbonInterface $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return [
            'response' => $this->clock(null, $call->response_due_at, $call->response_warn_at, $call->responded_at, null, $now)['state'],
            'resolution' => $this->clock(null, $call->resolution_due_at, $call->resolution_warn_at, $call->resolved_at ?? $call->cancelled_at, $call->sla_paused_at, $now)['state'],
        ];
    }

    /** @return array{state: string, minutes: int|null} minutes left (negative = overdue), in working minutes (null when no calendar was given) */
    private function clock(?ServiceCalendar $calendar, ?CarbonInterface $due, ?CarbonInterface $warn, ?CarbonInterface $done, ?CarbonInterface $pausedAt, CarbonInterface $now): array
    {
        if ($due === null) {
            return ['state' => self::NONE, 'minutes' => null];
        }

        if ($done !== null) {
            return ['state' => $done->getTimestamp() <= $due->getTimestamp() ? self::MET : self::MISSED, 'minutes' => null];
        }

        $left = $calendar === null ? null : ($now->getTimestamp() <= $due->getTimestamp() ? $calendar->minutesBetween($now, $due) : -$calendar->minutesBetween($due, $now));

        if ($pausedAt !== null) {
            return ['state' => self::PAUSED, 'minutes' => $left];
        }

        if ($now->getTimestamp() > $due->getTimestamp()) {
            return ['state' => self::BREACHED, 'minutes' => $left === null ? null : min($left, -1)];
        }

        return ['state' => $warn !== null && $now->getTimestamp() >= $warn->getTimestamp() ? self::WARNING : self::OK, 'minutes' => $left];
    }

    private function setResolution(SupportCall $call, SlaPolicy $policy, CarbonInterface $from): void
    {
        $target = $policy->target($call->priority);

        if ($target === null) {
            return;
        }

        $calendar = $this->defaults->calendar($policy->continuous);
        $call->resolution_due_at = $calendar->addMinutes($from, $target->resolution_minutes);
        $call->resolution_warn_at = $calendar->addMinutes($from, $this->share($target->resolution_minutes, $policy->warning_percent));
    }

    private function share(int $minutes, int $percent): int
    {
        return (int) floor($minutes * max(1, min(99, $percent)) / 100);
    }

    private function policyOf(SupportCall $call): ?SlaPolicy
    {
        return $call->sla_policy_id === null ? null : SlaPolicy::query()->find($call->sla_policy_id);
    }
}
