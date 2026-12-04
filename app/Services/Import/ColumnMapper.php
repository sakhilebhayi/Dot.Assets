<?php

declare(strict_types=1);

namespace App\Services\Import;

/** Matches the headers of a file to the fields of an import kind: suggestions from names people actually use, and the check that a chosen mapping is whole. */
final class ColumnMapper
{
    /** A header or label reduced to its letters and digits, so "Asset No." and "asset_no" are the same. */
    public static function squash(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($text));
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, array{label: string, required: bool, hint: string, aliases: list<string>}>  $fields
     * @return array<string, string> field => the header that looks like it
     */
    public static function suggest(array $headers, array $fields): array
    {
        $byHeader = [];

        foreach ($headers as $header) {
            $key = self::squash($header);

            if ($key !== '' && ! isset($byHeader[$key])) {
                $byHeader[$key] = $header;
            }
        }

        $suggested = [];
        $used = [];

        foreach ($fields as $field => $spec) {
            $names = array_merge([$field, $spec['label']], $spec['aliases']);

            foreach ($names as $name) {
                $key = self::squash($name);

                if (isset($byHeader[$key]) && ! isset($used[$byHeader[$key]])) {
                    $suggested[$field] = $byHeader[$key];
                    $used[$byHeader[$key]] = true;

                    break;
                }
            }
        }

        return $suggested;
    }

    /**
     * What is wrong with a chosen mapping, in words; empty when it is whole.
     *
     * @param  array<string, string>  $mapping  field => header
     * @param  list<string>  $headers
     * @param  array<string, array{label: string, required: bool, hint: string, aliases: list<string>}>  $fields
     * @return list<string>
     */
    public static function problems(array $mapping, array $headers, array $fields): array
    {
        $problems = [];

        foreach ($fields as $field => $spec) {
            if ($spec['required'] && blank($mapping[$field] ?? null)) {
                $problems[] = "Choose the column that holds the {$spec['label']}.";
            }
        }

        $usedHeaders = [];

        foreach ($mapping as $field => $header) {
            if (! isset($fields[$field])) {
                $problems[] = "\"{$field}\" is not a column this import knows.";

                continue;
            }

            if (! in_array($header, $headers, true)) {
                $problems[] = "The column \"{$header}\" is not in the file.";

                continue;
            }

            if (isset($usedHeaders[$header])) {
                $problems[] = "The column \"{$header}\" is chosen for both {$fields[$usedHeaders[$header]]['label']} and {$fields[$field]['label']}.";
            }

            $usedHeaders[$header] = $field;
        }

        return array_values(array_unique($problems));
    }
}
