<?php

namespace App\Services\Operations;

use App\Models\AvailabilityProbe;
use App\Models\Outage;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * System availability (spec section 34), from records and nothing else.
 *
 *  - A heartbeat (every few minutes, kept on under the essential-only cron order) writes a probe: the service was alive and the database answered, and how long it took.
 *  - A service that is down cannot record that it is down, so a gap longer than `gap_minutes` between two heartbeats is recorded as an UNPLANNED outage when the next
 *    heartbeat arrives, marked source "gap" (the page says it was found afterwards). Administrators can also record an outage by hand, planned or unplanned.
 *  - Availability for a period is 100 x (1 - unplanned downtime / measured time). Planned outages are taken out of both the downtime and the measured time. The
 *    measured time starts at the first heartbeat in the period, so a month the service was not yet watched is never claimed as 100%. With no heartbeat at all in the
 *    period the answer is null (no record), never an invented figure.
 */
class Availability
{
    public function __construct(private readonly AuditLog $audit) {}

    /** Record that the service is alive now. Returns the probe. */
    public function heartbeat(?CarbonImmutable $now = null): AvailabilityProbe
    {
        $now ??= CarbonImmutable::now();
        $started = microtime(true);
        $ok = true;

        try {
            DB::select('select 1');
        } catch (\Throwable) {
            $ok = false;
        }

        $latency = (int) round((microtime(true) - $started) * 1000);
        $previous = AvailabilityProbe::query()->latest('recorded_at')->first();

        if ($previous !== null && $ok) {
            $last = CarbonImmutable::parse($previous->recorded_at);
            $gap = (int) $last->diffInMinutes($now, true);

            if ($gap > (int) config('assets.operations.gap_minutes', 15) && ! $this->covered($last, $now)) {
                Outage::query()->create([
                    'kind' => 'unplanned', 'source' => 'gap', 'started_at' => $last, 'ended_at' => $now,
                    'summary' => "No sign of life for {$gap} minutes (found when the service came back).",
                ]);
            }
        }

        return AvailabilityProbe::query()->create(['recorded_at' => $now, 'ok' => $ok, 'latency_ms' => $latency, 'source' => 'heartbeat']);
    }

    /** @param  'planned'|'unplanned'  $kind */
    public function record(User $by, string $kind, CarbonImmutable $from, ?CarbonImmutable $to, string $summary): Outage
    {
        if (! in_array($kind, ['planned', 'unplanned'], true)) {
            throw new InvalidArgumentException('An outage is planned or unplanned.');
        }

        if ($to !== null && $to->lessThanOrEqualTo($from)) {
            throw new InvalidArgumentException('An outage must end after it starts.');
        }

        if (trim($summary) === '') {
            throw new InvalidArgumentException('Say what happened.');
        }

        return DB::transaction(function () use ($by, $kind, $from, $to, $summary): Outage {
            $outage = Outage::query()->create(['kind' => $kind, 'source' => 'manual', 'started_at' => $from, 'ended_at' => $to, 'summary' => mb_substr(trim($summary), 0, 300), 'recorded_by' => $by->getKey()]);
            $this->audit->record('operations.outage_recorded', ['actor' => $by, 'subject_type' => 'outage', 'subject_id' => $outage->getKey(), 'after' => ['kind' => $kind, 'from' => $from->toIso8601String(), 'to' => $to?->toIso8601String()]]);

            return $outage;
        });
    }

    public function close(User $by, Outage $outage, CarbonImmutable $at): void
    {
        if ($outage->ended_at !== null) {
            throw new InvalidArgumentException('That outage has already ended.');
        }

        if ($at->lessThanOrEqualTo($outage->started_at)) {
            throw new InvalidArgumentException('An outage must end after it starts.');
        }

        DB::transaction(function () use ($by, $outage, $at): void {
            $outage->forceFill(['ended_at' => $at])->save();
            $this->audit->record('operations.outage_closed', ['actor' => $by, 'subject_type' => 'outage', 'subject_id' => $outage->getKey(), 'after' => ['to' => $at->toIso8601String()]]);
        });
    }

    /**
     * @return array{percent: float|null, measured_minutes: int, downtime_minutes: int, planned_minutes: int, since: CarbonImmutable|null}
     */
    public function figure(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $first = AvailabilityProbe::query()->where('recorded_at', '<', $to)->orderBy('recorded_at')->value('recorded_at');
        $none = ['percent' => null, 'measured_minutes' => 0, 'downtime_minutes' => 0, 'planned_minutes' => 0, 'since' => null];

        if ($first === null) {
            return $none;
        }

        $start = CarbonImmutable::parse($first)->greaterThan($from) ? CarbonImmutable::parse($first) : $from;

        if ($start->greaterThanOrEqualTo($to)) {
            return $none;
        }

        $planned = $this->merged('planned', $start, $to);
        $down = $this->subtract($this->merged('unplanned', $start, $to), $planned);
        $plannedMinutes = $this->minutes($planned);
        $downMinutes = $this->minutes($down);
        $measured = max(0, (int) round($start->diffInSeconds($to, true) / 60) - $plannedMinutes);

        return [
            'percent' => $measured === 0 ? null : round(100 * (1 - $downMinutes / $measured), 3),
            'measured_minutes' => $measured, 'downtime_minutes' => $downMinutes, 'planned_minutes' => $plannedMinutes, 'since' => $start,
        ];
    }

    /** @return list<array{month: string, percent: float|null, downtime_minutes: int}> the last $months calendar months, oldest first, in UTC */
    public function monthly(int $months, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $out = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $start = $now->startOfMonth()->subMonthsNoOverflow($i);
            $end = $i === 0 ? $now : $start->addMonth();
            $figure = $this->figure($start, $end);
            $out[] = ['month' => $start->format('Y-m'), 'percent' => $figure['percent'], 'downtime_minutes' => $figure['downtime_minutes']];
        }

        return $out;
    }

    /** @return array{alive: bool, last_seen: CarbonImmutable|null, minutes_ago: int|null} */
    public function current(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $last = AvailabilityProbe::query()->latest('recorded_at')->first();

        if ($last === null) {
            return ['alive' => false, 'last_seen' => null, 'minutes_ago' => null];
        }

        $ago = (int) CarbonImmutable::parse($last->recorded_at)->diffInMinutes($now, true);

        return ['alive' => $last->ok && $ago <= (int) config('assets.operations.gap_minutes', 15), 'last_seen' => CarbonImmutable::parse($last->recorded_at), 'minutes_ago' => $ago];
    }

    public function hasProbes(): bool
    {
        return Schema::hasTable('availability_probes') && AvailabilityProbe::query()->exists();
    }

    private function covered(CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return Outage::query()->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))->exists();
    }

    /**
     * The merged intervals of one kind, clipped to the period. An outage still open runs to the end of the period.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function merged(string $kind, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = Outage::query()->where('kind', $kind)->where('started_at', '<', $to)->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))->orderBy('started_at')->get();
        $intervals = [];

        foreach ($rows as $row) {
            $a = CarbonImmutable::parse($row->started_at)->greaterThan($from) ? CarbonImmutable::parse($row->started_at) : $from;
            $b = $row->ended_at === null || CarbonImmutable::parse($row->ended_at)->greaterThan($to) ? $to : CarbonImmutable::parse($row->ended_at);

            if ($b->greaterThan($a)) {
                $intervals[] = [$a, $b];
            }
        }

        $merged = [];

        foreach ($intervals as [$a, $b]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $a->lessThanOrEqualTo($merged[$last][1])) {
                if ($b->greaterThan($merged[$last][1])) {
                    $merged[$last][1] = $b;
                }
            } else {
                $merged[] = [$a, $b];
            }
        }

        return $merged;
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $intervals
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $minus
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function subtract(array $intervals, array $minus): array
    {
        foreach ($minus as [$ma, $mb]) {
            $next = [];

            foreach ($intervals as [$a, $b]) {
                if ($mb->lessThanOrEqualTo($a) || $ma->greaterThanOrEqualTo($b)) {
                    $next[] = [$a, $b];

                    continue;
                }

                if ($ma->greaterThan($a)) {
                    $next[] = [$a, $ma];
                }

                if ($mb->lessThan($b)) {
                    $next[] = [$mb, $b];
                }
            }

            $intervals = $next;
        }

        return $intervals;
    }

    /** @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $intervals */
    private function minutes(array $intervals): int
    {
        $seconds = 0;

        foreach ($intervals as [$a, $b]) {
            $seconds += $a->diffInSeconds($b, true);
        }

        return (int) round($seconds / 60);
    }
}
