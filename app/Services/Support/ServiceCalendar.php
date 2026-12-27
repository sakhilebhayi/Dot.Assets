<?php

declare(strict_types=1);

namespace App\Services\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** What a service clock needs from a calendar: add working minutes to an instant, and count the working minutes between two. */
interface ServiceCalendar
{
    /** The instant that is `$minutes` working minutes after `$from` (an instant outside working time starts counting at the next opening). */
    public function addMinutes(CarbonInterface $from, int $minutes): CarbonImmutable;

    /** Working minutes between two instants (0 when `$to` is not after `$from`). Whole minutes, rounded down. */
    public function minutesBetween(CarbonInterface $from, CarbonInterface $to): int;
}
