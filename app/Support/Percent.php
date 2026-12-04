<?php

declare(strict_types=1);

namespace App\Support;

/** A percentage a person typed ("98", "99,5", "99.95%") as basis points (hundredths of a percent), or null when it is not one. The one strict reader, like Cents. */
final class Percent
{
    public static function basisPoints(mixed $input): ?int
    {
        if (is_int($input)) {
            $input = (string) $input;
        }

        if (! is_string($input)) {
            return null;
        }

        $text = rtrim(trim($input), '%');
        $text = trim($text);

        if (preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?$/', $text, $m) !== 1) {
            return null;
        }

        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
