<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Support\Cents;
use Carbon\CarbonImmutable;

/**
 * Turns the text of a cell into a typed value, or says in plain words why it cannot. Pure: no database, no state. Dates are day first (the way South African
 * registers are kept), amounts are read as rand and cents, nothing is ever guessed silently into a different number.
 */
final class Normaliser
{
    public const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /** Collapse runs of white space (including the non-breaking space Excel adds) and trim. */
    public static function text(?string $value): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value));
    }

    /** @throws ValueRejected */
    public static function money(string $value): int
    {
        $raw = self::text($value);

        if (preg_match('/^\(.*\)$/', $raw) === 1 || str_contains($raw, '-') || str_contains($raw, '−')) {
            throw new ValueRejected('is negative. An asset cannot cost or be worth less than nothing.');
        }

        $stripped = (string) preg_replace('/^(R|ZAR|\$|€|£)\s*/i', '', $raw);

        if (preg_match('/^\d[\d\s,.]*$/', $stripped) !== 1) {
            throw new ValueRejected('is not an amount. Use digits such as 12500 or 12 500.50.');
        }

        $cents = Cents::parse($stripped);

        if ($cents === null) {
            throw new ValueRejected('is not an amount, or is too large.');
        }

        return $cents;
    }

    /** @throws ValueRejected */
    public static function wholeNumber(string $value, int $min, int $max): int
    {
        $raw = self::text($value);

        if (preg_match('/^\d+([.,]0+)?$/', $raw) !== 1) {
            throw new ValueRejected('is not a whole number.');
        }

        $n = (int) $raw;

        if ($n < $min || $n > $max) {
            throw new ValueRejected("must be between {$min} and {$max}.");
        }

        return $n;
    }

    /**
     * A date as YYYY-MM-DD. Accepts 2025-03-31, 31/03/2025, 31-03-2025, 31.03.2025, 2025/03/31, 31 Mar 2025, 31 March 2025, a date with a time, and the day
     * numbers a spreadsheet keeps (45000 is 15 March 2023). A day first reading is always used for the slash forms.
     *
     * @throws ValueRejected
     */
    public static function date(string $value): string
    {
        $raw = self::text($value);
        $date = null;

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', $raw, $m) === 1) {
            $date = self::make((int) $m[1], (int) $m[2], (int) $m[3]);
        } elseif (preg_match('/^(\d{1,2})[-\/. ](\d{1,2})[-\/. ](\d{4})(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?$/', $raw, $m) === 1) {
            $date = self::make((int) $m[3], (int) $m[2], (int) $m[1]);
        } elseif (preg_match('/^(\d{1,2})[-\/. ]([A-Za-z]{3,9})[-\/. ,]*(\d{4})$/', $raw, $m) === 1) {
            $month = self::MONTHS[strtolower(substr($m[2], 0, 3))] ?? self::MONTHS[strtolower($m[2])] ?? null;
            $date = $month === null ? null : self::make((int) $m[3], $month, (int) $m[1]);
        } elseif (preg_match('/^\d{5}(\.\d+)?$/', $raw) === 1) {
            $serial = (int) floor((float) $raw);
            $date = $serial >= 1 && $serial < 2958466 ? CarbonImmutable::parse($serial < 60 ? '1899-12-31' : '1899-12-30')->addDays($serial)->format('Y-m-d') : null;
        }

        if ($date === null) {
            throw new ValueRejected('is not a date. Use 2025-03-31 or 31/03/2025 (day first).');
        }

        $year = (int) substr($date, 0, 4);

        if ($year < 1900 || $year > 2200) {
            throw new ValueRejected('is outside the years a register can hold (1900 to 2200).');
        }

        return $date;
    }

    /**
     * Match a cell against a list of allowed values by value or by label, ignoring case.
     *
     * @param  array<string, string>  $allowed  value => label
     *
     * @throws ValueRejected
     */
    public static function choice(string $value, array $allowed): string
    {
        $needle = mb_strtolower(self::text($value));

        foreach ($allowed as $key => $label) {
            if ($needle === mb_strtolower((string) $key) || $needle === mb_strtolower($label) || $needle === str_replace('_', ' ', mb_strtolower((string) $key))) {
                return (string) $key;
            }
        }

        throw new ValueRejected('is not one of: '.implode(', ', array_values($allowed)).'.');
    }

    public static function yesNo(string $value): bool
    {
        $needle = mb_strtolower(self::text($value));

        if (in_array($needle, ['1', 'y', 'yes', 'true', 'disposed', 'x'], true)) {
            return true;
        }

        if (in_array($needle, ['', '0', 'n', 'no', 'false'], true)) {
            return false;
        }

        throw new ValueRejected('is not yes or no.');
    }

    /** The lookup key of a cell: trimmed, one space, lower case. */
    public static function key(?string $value): string
    {
        return mb_strtolower(self::text($value));
    }

    /** A cell cut short for the report, with no line breaks, so a report line stays a line. */
    public static function snippet(?string $value, int $max = 100): string
    {
        $text = self::text($value);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    private static function make(int $year, int $month, int $day): ?string
    {
        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }
}
