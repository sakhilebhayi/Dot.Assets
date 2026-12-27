<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Operations\Capacity;
use Illuminate\Console\Command;

/** Takes today's capacity snapshot (database and file sizes, rows per table) and removes snapshots past their keep period. Sends nothing, so it is paused under the essential-only order. */
class CapacitySnapshot extends Command
{
    protected $signature = 'assets:capacity-snapshot';

    protected $description = 'Record today\'s database and storage size and the rows in every table.';

    public function handle(Capacity $capacity): int
    {
        $snapshot = $capacity->take();
        $removed = $capacity->prune();
        $this->info("Snapshot for {$snapshot->taken_on->toDateString()}: database {$snapshot->db_bytes} bytes, files {$snapshot->storage_bytes} bytes. Old snapshots removed: {$removed}.");

        return self::SUCCESS;
    }
}
