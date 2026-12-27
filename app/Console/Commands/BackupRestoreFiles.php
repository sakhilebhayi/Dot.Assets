<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Operations\Backups;
use Illuminate\Console\Command;

/** Puts the private files (documents, imports, scan and condition photos) of a backup back, each checked against the hash it had. Never touches the database. */
class BackupRestoreFiles extends Command
{
    protected $signature = 'assets:backup-restore-files {file? : The backup file name (the newest if left out)} {--to= : Restore under this directory instead of the live disks (for a drill)} {--force : Replace a file that is already there with different content}';

    protected $description = 'Restore the private files of a backup, verified file by file.';

    public function handle(Backups $backups): int
    {
        try {
            $name = $this->argument('file') ?: ($backups->newest()['file'] ?? throw new \RuntimeException('There is no backup to restore from.'));
            $result = $backups->restoreFiles((string) $name, $this->option('to') ?: null, (bool) $this->option('force'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$result['restored']} files restored, {$result['unchanged']} already there and identical.");

        foreach ($result['refused'] as $line) {
            $this->warn('  refused  '.$line);
        }

        return $result['refused'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
