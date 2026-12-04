<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Operations\Backups;
use Illuminate\Console\Command;

/** Restores a backup into a temporary database (never the live one) and checks it. With no file named, the newest backup is tested. */
class BackupVerify extends Command
{
    protected $signature = 'assets:backup-verify {file? : The backup file name}';

    protected $description = 'Restore-test a backup into a temporary database and verify it.';

    public function handle(Backups $backups): int
    {
        $result = $backups->restoreTest($this->argument('file'));
        $this->info("Restore test of {$result['file']}: ".($result['ok'] ? 'PASSED' : 'FAILED'));

        foreach ($result['checks'] as $check) {
            $this->line(($check['ok'] ? '  pass  ' : '  FAIL  ').$check['name'].': '.$check['detail']);
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
