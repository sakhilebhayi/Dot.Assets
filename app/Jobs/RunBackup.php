<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Operations\Backups;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Takes a backup and restore-tests it, off the web request. Not retried: a second copy of a failed one would only repeat it. */
class RunBackup implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function handle(Backups $backups): void
    {
        $taken = $backups->take();
        $backups->restoreTest($taken['file']);
    }
}
