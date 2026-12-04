<?php

declare(strict_types=1);

namespace App\Support;

/** Money is whole cents in the database. This turns what a person types into cents and cents into what they read, in one place. */
final class Cents
{
    /**
     * What a person typed into whole cents, or null when it is not an unambiguous, non-negative amount. Accepted: digits with an optional leading currency mark
     * (R, ZAR, $, euro, pound), spaces or commas or dots as thousands separators in groups of three, and one decimal mark followed by one or two digits
     * ("1 234,56", "1234.5", "R1,234.50", "1500", "1,500", "1.234.567,89"). Everything else is refused rather than guessed (round 3 review F6): a minus sign,
     * brackets, an exponent or any other letter, more than two decimals ("1500.555"), a separator that could be either a decimal or a thousands mark and breaks
     * the grouping ("0.001", "12,34,567"), and more than twelve digits before the decimal mark.
     */
    public static function parse(mixed $input): ?int
    {
        // Anything that is not text (a JSON number, a list, a boolean) is not an amount somebody typed: refuse it instead of failing on the type (round 4).
        if (is_int($input)) {
            $input = (string) $input;
        }

        if (! is_string($input)) {
            return null;
        }

        $text = trim($input);

        if ($text === '') {
            return null;
        }

        $text = (string) preg_replace('/^(?:ZAR|R|\$|€|£)\s*/iu', '', $text);

        // A space inside the number is only a thousands separator: groups of exactly three after a first group of one to three digits ("12 500", "1 234 567,50").
        // "12 34" or "1 2" is somebody's typo, not R1 234 (round 4).
        if (preg_match('/[\s\x{00A0}\x{202F}]/u', $text) === 1 && preg_match('/^\d{1,3}(?:[\s\x{00A0}\x{202F}]\d{3})+(?:[.,]\d{1,2})?$/u', $text) !== 1) {
            return null;
        }

        $text = (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $text);

        if ($text === '' || preg_match('/^\d[\d.,]*$/', $text) !== 1) {
            return null;
        }

        $lastDot = strrpos($text, '.');
        $lastComma = strrpos($text, ',');
        $mark = null;

        if ($lastDot !== false && $lastComma !== false) {
            $mark = $lastDot > $lastComma ? '.' : ',';
        } elseif ($lastDot !== false || $lastComma !== false) {
            $only = $lastDot !== false ? '.' : ',';
            $after = strlen($text) - 1 - (int) strrpos($text, $only);

            // One separator with one or two digits after it is a decimal mark. Three digits after is a thousands separator (or a typo we refuse below).
            // Anything else (a lone separator with more digits after it, or repeated separators) is thousands grouping, which the grouping check enforces.
            $mark = (substr_count($text, $only) === 1 && ($after === 1 || $after === 2)) ? $only : null;
        }

        $whole = $text;
        $fraction = '00';

        if ($mark !== null) {
            $at = (int) strrpos($text, $mark);
            $whole = substr($text, 0, $at);
            $decimals = substr($text, $at + 1);

            if (preg_match('/^\d{1,2}$/', $decimals) !== 1 || $whole === '') {
                return null;
            }

            $fraction = str_pad($decimals, 2, '0');
        }

        // What is left in $whole is digits with thousands separators: either plain digits, or groups "1" to "3" digits then groups of exactly three,
        // all using the same separator and never the decimal mark.
        if (preg_match('/^\d+$/', $whole) === 1) {
            $digits = $whole;
        } elseif (preg_match('/^[1-9]\d{0,2}(?:([.,])\d{3})(?:\1\d{3})*$/', $whole, $m) === 1 && ($mark === null || $m[1] !== $mark)) {
            $digits = (string) preg_replace('/[.,]/', '', $whole);
        } else {
            return null;
        }

        if (strlen($digits) > 12) {
            return null;
        }

        return ((int) $digits) * 100 + (int) $fraction;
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
