<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\CapacitySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Capacity (spec section 36): once a day the size of the database (and, on SQLite, of its write-ahead log) and of the private files, and the number of rows in every table,
 * so growth can be seen and a simple projection made. The projection is a straight line through the oldest and newest snapshot of the last 90 days; it says "not enough
 * history" rather than guess from fewer than two snapshots a week apart.
 */
class Capacity
{
    public function __construct(private readonly StorageUsage $storage) {}

    public function take(?CarbonImmutable $day = null): CapacitySnapshot
    {
        $day ??= CarbonImmutable::today();
        $tables = [];

        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing()) as $table) {
            $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;

            if (str_starts_with($name, 'sqlite_')) {
                continue;
            }

            $tables[$name] = (int) DB::table($name)->count();
        }

        ksort($tables);
        [$db, $wal] = $this->databaseBytes();

        return CapacitySnapshot::query()->updateOrCreate(['taken_on' => $day->toDateString()], ['db_bytes' => $db, 'wal_bytes' => $wal, 'storage_bytes' => $this->storage->totalAll(), 'tables' => $tables]);
    }

    /** @return array{0: int, 1: int} database bytes and write-ahead-log bytes (0 outside SQLite) */
    public function databaseBytes(): array
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $pages = (int) (DB::selectOne('pragma page_count')->page_count ?? 0);
            $size = (int) (DB::selectOne('pragma page_size')->page_size ?? 0);
            $file = (string) (DB::connection()->getConfig('database') ?? '');
            $wal = $file !== '' && $file !== ':memory:' && is_file($file.'-wal') ? (int) filesize($file.'-wal') : 0;

            return [$pages * $size, $wal];
        }

        if ($driver === 'pgsql') {
            return [(int) (DB::selectOne('select pg_database_size(current_database()) as bytes')->bytes ?? 0), 0];
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return [(int) (DB::selectOne('select sum(data_length + index_length) as bytes from information_schema.tables where table_schema = database()')->bytes ?? 0), 0];
        }

        return [0, 0];
    }

    /** @return array{journal_mode: string|null, wal_bytes: int, wal_ok: bool, note: string} */
    public function walHealth(): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return ['journal_mode' => null, 'wal_bytes' => 0, 'wal_ok' => true, 'note' => 'The write-ahead log applies to SQLite only.'];
        }

        $mode = (string) (DB::selectOne('pragma journal_mode')->journal_mode ?? '');
        [, $wal] = $this->databaseBytes();
        $limit = 64 * 1024 * 1024;

        return [
            'journal_mode' => $mode, 'wal_bytes' => $wal, 'wal_ok' => $wal <= $limit,
            'note' => $wal > $limit ? 'The write-ahead log is over 64 MB: a checkpoint is not completing (a long reader, or the queue worker never idle).' : 'The write-ahead log is a normal size.',
        ];
    }

    /** @return array{per_day_bytes: float, in_90_days_bytes: int, from: string, to: string}|null null when there is not enough history */
    public function projection(): ?array
    {
        $recent = CapacitySnapshot::query()->where('taken_on', '>=', CarbonImmutable::today()->subDays(90)->toDateString())->orderBy('taken_on')->get();

        if ($recent->count() < 2) {
            return null;
        }

        $first = $recent->first();
        $last = $recent->last();
        $days = $first->taken_on->diffInDays($last->taken_on, true);

        if ($days < 7) {
            return null;
        }

        $perDay = (($last->db_bytes + $last->storage_bytes) - ($first->db_bytes + $first->storage_bytes)) / $days;

        return ['per_day_bytes' => round($perDay, 1), 'in_90_days_bytes' => (int) round($last->db_bytes + $last->storage_bytes + $perDay * 90), 'from' => $first->taken_on->toDateString(), 'to' => $last->taken_on->toDateString()];
    }

    /** Snapshots older than the keep period are removed. */
    public function prune(): int
    {
        return CapacitySnapshot::query()->where('taken_on', '<', CarbonImmutable::today()->subDays((int) config('assets.operations.capacity_keep_days', 800))->toDateString())->delete();
    }
}
