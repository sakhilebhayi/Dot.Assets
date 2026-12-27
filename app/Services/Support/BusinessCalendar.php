<?php

declare(strict_types=1);

namespace App\Services\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Support hours as arithmetic (spec sections 20 and 21): the working days, the hour the desk opens and closes, a time zone, and the days it is shut. Everything is
 * done in whole seconds in that time zone, a day at a time, so a weekend, a holiday or a clock change can never be miscounted by a minute. The clock does not
 * run outside the hours; an instant after closing starts counting at the next opening.
 *
 * Pure: it reads nothing from the database (SupportDefaults::calendar() builds it), so the same arithmetic is tested with a frozen clock and no fixtures.
 */
final class BusinessCalendar implements ServiceCalendar
{
    /** No window of working time is longer than this many days; a calendar with none stops the search rather than looping. */
    private const HORIZON_DAYS = 800;

    /**
     * @param  list<int>  $workingDays  ISO weekdays, 1 = Monday
     * @param  list<string>  $holidays  Y-m-d, in the calendar's own time zone
     */
    public function __construct(
        private readonly array $workingDays,
        private readonly int $opensMinute,
        private readonly int $closesMinute,
        private readonly string $timezone,
        private readonly array $holidays = [],
    ) {}

    public static function minutesOf(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm.':0'));

        return $h * 60 + $m;
    }

    public function isWorkingDay(CarbonInterface $day): bool
    {
        return in_array($day->dayOfWeekIso, $this->workingDays, true) && ! in_array($day->format('Y-m-d'), $this->holidays, true);
    }

    public function addMinutes(CarbonInterface $from, int $minutes): CarbonImmutable
    {
        $t = CarbonImmutable::instance($from)->setTimezone($this->timezone);

        if ($minutes <= 0 || $this->windowSeconds() <= 0 || $this->workingDays === []) {
            return $t->setTimezone($from->getTimezone());
        }

        $remaining = $minutes * 60;
        $t = $this->openingAtOrAfter($t);

        for ($guard = 0; $guard < self::HORIZON_DAYS * 4; $guard++) {
            $closes = $this->at($t, $this->closesMinute);
            $available = $closes->getTimestamp() - $t->getTimestamp();

            if ($remaining <= $available) {
                return $t->addSeconds($remaining)->setTimezone($from->getTimezone());
            }

            $remaining -= $available;
            $t = $this->openingAtOrAfter($closes->addDay()->startOfDay());
        }

        return $t->setTimezone($from->getTimezone());
    }

    public function minutesBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        if ($to->getTimestamp() <= $from->getTimestamp() || $this->windowSeconds() <= 0 || $this->workingDays === []) {
            return 0;
        }

        $start = CarbonImmutable::instance($from)->setTimezone($this->timezone);
        $end = CarbonImmutable::instance($to)->setTimezone($this->timezone);
        $seconds = 0;

        for ($day = $start->startOfDay(), $guard = 0; $day->getTimestamp() <= $end->getTimestamp() && $guard < self::HORIZON_DAYS * 4; $day = $day->addDay()->startOfDay(), $guard++) {
            if (! $this->isWorkingDay($day)) {
                continue;
            }

            $dayFrom = max($start->getTimestamp(), $this->at($day, $this->opensMinute)->getTimestamp());
            $dayUntil = min($end->getTimestamp(), $this->at($day, $this->closesMinute)->getTimestamp());

            if ($dayUntil > $dayFrom) {
                $seconds += $dayUntil - $dayFrom;
            }
        }

        return intdiv($seconds, 60);
    }

    /** The first working instant at or after `$t`. */
    public function openingAtOrAfter(CarbonImmutable $t): CarbonImmutable
    {
        for ($guard = 0; $guard < self::HORIZON_DAYS; $guard++) {
            if ($this->isWorkingDay($t)) {
                $opens = $this->at($t, $this->opensMinute);
                $closes = $this->at($t, $this->closesMinute);

                if ($t->getTimestamp() < $opens->getTimestamp()) {
                    return $opens;
                }

                if ($t->getTimestamp() < $closes->getTimestamp()) {
                    return $t;
                }
            }

            $t = $t->addDay()->startOfDay();
        }

        return $t;
    }

    private function at(CarbonImmutable $day, int $minuteOfDay): CarbonImmutable
    {
        return $day->startOfDay()->addMinutes($minuteOfDay);
    }

    private function windowSeconds(): int
    {
        return ($this->closesMinute - $this->opensMinute) * 60;
    }
}
