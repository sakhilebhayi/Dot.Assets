<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Operations\Backups;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Restore-tests one backup (the newest when none is named) into a temporary database, off the web request. */
class RunRestoreTest implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly ?string $file = null) {}

    public function handle(Backups $backups): void
    {
        $backups->restoreTest($this->file);
    }
}
