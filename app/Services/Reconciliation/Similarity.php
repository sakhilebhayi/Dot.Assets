<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

/** Plain, deterministic text and number closeness for the fuzzy layer: no randomness, no external service, the same answer every run. */
final class Similarity
{
    /** Words that say nothing about which asset it is. */
    private const STOP = ['the', 'and', 'for', 'with', 'new', 'old', 'set', 'unit', 'item', 'asset'];

    /** @return list<string> lower-case words of three or more characters, without filler words, each once */
    public static function tokens(?string $text): array
    {
        $clean = mb_strtolower((string) $text);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $w) => mb_strlen($w) >= 3 && ! in_array($w, self::STOP, true))));
    }

    /** 0 to 100: how much of the words two descriptions share, or how alike the whole strings read, whichever is higher. */
    public static function text(?string $a, ?string $b): int
    {
        $a = mb_strtolower(trim((string) $a));
        $b = mb_strtolower(trim((string) $b));

        if ($a === '' || $b === '') {
            return 0;
        }

        $ta = self::tokens($a);
        $tb = self::tokens($b);
        $union = count(array_unique(array_merge($ta, $tb)));
        $jaccard = $union === 0 ? 0 : (int) round(100 * count(array_intersect($ta, $tb)) / $union);

        similar_text(mb_substr($a, 0, 200), mb_substr($b, 0, 200), $percent);

        return max($jaccard, (int) round($percent));
    }

    /** 0 to 100: 100 inside the tolerance, falling in a straight line to 0 once the difference is about 11% of the larger amount (a 1% difference scores 90). */
    public static function amount(int $a, int $b, int $toleranceCents, int $toleranceBp): int
    {
        $difference = abs($a - $b);

        if (ReconciliationRules::within($difference, max(abs($a), abs($b)), $toleranceCents, $toleranceBp)) {
            return 100;
        }

        $base = max(abs($a), abs($b), 1);

        return max(0, (int) round(100 - 1000 * $difference / $base));
    }

    /** 0 to 100: 100 inside the tolerance in days, falling to 0 at a year apart. Unknown on either side scores 50 (neither for nor against). */
    public static function date(?string $a, ?string $b, int $toleranceDays): int
    {
        if ($a === null || $b === null || $a === '' || $b === '') {
            return 50;
        }

        $days = abs((int) round((strtotime($a) - strtotime($b)) / 86400));

        if ($days <= $toleranceDays) {
            return 100;
        }

        return max(0, (int) round(100 - 100 * ($days - $toleranceDays) / 365));
    }
}
