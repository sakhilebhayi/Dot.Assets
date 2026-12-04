<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Support\Sla;

/** How the support pages say a service-level state and a span of working time, in words, so colour is never the only signal. */
final class SupportView
{
    /** @return 'pos'|'cau'|'crit'|'neutral' */
    public static function tone(string $state): string
    {
        return match ($state) {
            Sla::OK, Sla::MET => 'pos',
            Sla::WARNING => 'cau',
            Sla::BREACHED, Sla::MISSED => 'crit',
            default => 'neutral',
        };
    }

    public static function word(string $state): string
    {
        return match ($state) {
            Sla::OK => 'Within target',
            Sla::WARNING => 'Close to target',
            Sla::BREACHED => 'Target missed',
            Sla::MET => 'Target met',
            Sla::MISSED => 'Target was missed',
            Sla::PAUSED => 'Clock stopped',
            default => 'No target',
        };
    }

    /** Working minutes as "2 h 15 min" (the support hours, not the wall clock). */
    public static function duration(int $minutes): string
    {
        $minutes = abs($minutes);
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $hours === 0 => "{$rest} min",
            $rest === 0 => "{$hours} h",
            default => "{$hours} h {$rest} min",
        };
    }
}
