<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Integrations\ScheduledImports;
use Illuminate\Console\Command;

/** Hourly: fetch every scheduled import source that is due (each is off until its owner switches it on). A fetched file only becomes a batch a person must still submit and a second person approve. */
class SourcesRun extends Command
{
    protected $signature = 'assets:sources-run';

    protected $description = 'Fetch the scheduled import sources that are due.';

    public function handle(ScheduledImports $imports): int
    {
        $this->info('Import sources: '.$imports->runDue().' fetched.');

        return self::SUCCESS;
    }
}
