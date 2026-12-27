<?php

declare(strict_types=1);

namespace App\Services\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** A 24/7 clock: every minute counts. Used by a service level that is not tied to support hours. */
final class ContinuousCalendar implements ServiceCalendar
{
    public function addMinutes(CarbonInterface $from, int $minutes): CarbonImmutable
    {
        return CarbonImmutable::instance($from)->addMinutes($minutes);
    }

    public function minutesBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        return $to->getTimestamp() <= $from->getTimestamp() ? 0 : intdiv($to->getTimestamp() - $from->getTimestamp(), 60);
    }
}
