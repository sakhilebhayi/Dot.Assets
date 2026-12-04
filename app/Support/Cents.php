<?php

declare(strict_types=1);

namespace App\Support;

/** Money is whole cents in the database. This turns what a person types into cents and cents into what they read, in one place. */
final class Cents
{
    /** "1 234,56", "1234.5", "R1,234.50", "1500" => cents; null when it is not an amount (or is negative). */
    public static function parse(?string $input): ?int
    {
        $text = trim((string) $input);

        if ($text === '') {
            return null;
        }

        $text = (string) preg_replace('/[^\d.,]/', '', $text);

        if ($text === '' || ! preg_match('/\d/', $text)) {
            return null;
        }

        // The last separator is the decimal mark only when one or two digits follow it; everything else is a thousands separator.
        if (preg_match('/^(.*)[.,](\d{1,2})$/', $text, $m)) {
            $whole = (string) preg_replace('/[.,]/', '', $m[1]);
            $fraction = str_pad($m[2], 2, '0');
        } else {
            $whole = (string) preg_replace('/[.,]/', '', $text);
            $fraction = '00';
        }

        if ($whole === '') {
            $whole = '0';
        }

        if (strlen($whole) > 12) {
            return null;
        }

        return ((int) $whole) * 100 + (int) $fraction;
    }

    public static function format(int $cents): string
    {
        return CurrentOrganisation::currencySymbol().' '.number_format($cents / 100, 2, '.', ' ');
    }

    /** What an edit form shows in an amount box: plain digits with a dot, no symbol or spaces. */
    public static function plain(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
