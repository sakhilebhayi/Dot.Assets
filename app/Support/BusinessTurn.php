<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One change at a time in a business.
 *
 * On SQLite a transaction takes the database's one write lock when it starts, so everything read inside it is still true when it writes. Other databases let two
 * transactions of the same business run side by side. There, each transaction starts by holding the business's audit chain, the row every change has to extend
 * anyway: the next change waits, reads what the first one saved, and decides on that. Other businesses, and everybody who only reads, are not held up.
 */
final class BusinessTurn
{
    /** Called when a transaction starts. A business that cannot be held in time leaves no transaction open behind it. */
    public static function begin(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite' || $connection->transactionLevel() !== 1 || ($business = CurrentOrganisation::id()) === null) {
            return;
        }

        try {
            self::hold($business);
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    /** The end of a chain, held until the transaction ends. Chain 0 is for what belongs to no business. */
    public static function hold(int $chain): object
    {
        return LockedRow::of('audit_chains', ['chain' => $chain], ['head_seq' => 0, 'head_hash' => str_repeat('0', 64)]);
    }

    /**
     * A change to one thing, decided on what is saved now and not on what the page showed when it was opened: it may have been decided, closed or removed since.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function fresh(Model $thing, Closure $change): mixed
    {
        return DB::transaction(function () use ($thing, $change) {
            $thing->refresh();

            return $change();
        });
    }
}
