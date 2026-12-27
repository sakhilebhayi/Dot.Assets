<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Operations\Backups;
use Illuminate\Console\Command;

/** Takes a backup of the SQLite database to the private disk with its manifest, then proves the newest copy with a restore test. Paused under the essential-only order (owner decision). */
class Backup extends Command
{
    protected $signature = 'assets:backup {--no-verify : Skip the restore test}';

    protected $description = 'Take a verified backup of the database (SQLite).';

    public function handle(Backups $backups): int
    {
        $taken = $backups->take();
        $this->info("Backup {$taken['file']}: {$taken['bytes']} bytes, {$taken['tables']} tables, {$taken['files']} files listed, integrity: {$taken['integrity']}.");

        foreach ($taken['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($this->option('no-verify')) {
            return $taken['integrity'] === 'ok' ? self::SUCCESS : self::FAILURE;
        }

        $result = $backups->restoreTest($taken['file']);

        foreach ($result['checks'] as $check) {
            $this->line(($check['ok'] ? '  pass  ' : '  FAIL  ').$check['name'].': '.$check['detail']);
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
