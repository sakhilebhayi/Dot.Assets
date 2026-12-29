<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * One counter's row, held until the transaction ends, and made first when it does not exist yet. Asking for the row comes before making it: on MariaDB, making a
 * row that is already there takes a lock others can share, and two people who both hold that one wait for each other for ever.
 */
final class LockedRow
{
    /**
     * @param  array<string, int|string>  $which  the columns that name the row; there must be a unique index on them
     * @param  array<string, int|string>  $start  what a new row begins with
     */
    public static function of(string $table, array $which, array $start): object
    {
        $row = fn (): ?object => DB::table($table)->where($which)->lockForUpdate()->first();

        if (($found = $row()) !== null) {
            return $found;
        }

        DB::table($table)->upsert([$which + $start], array_keys($which), [array_key_first($which)]);

        return $row() ?? throw new RuntimeException("The row of {$table} could not be opened.");
    }
}
