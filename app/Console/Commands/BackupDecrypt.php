<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Operations\Backups;
use Illuminate\Console\Command;

/** Writes one stored backup file (the database copy or the files archive) in plain form to a path you name, decrypting it when it was sealed. For a restore. */
class BackupDecrypt extends Command
{
    protected $signature = 'assets:backup-decrypt {file : The backup file name, for example assets-20261204-020000.sqlite} {to : A path that does not exist yet} {--files : Take the private files archive instead of the database copy}';

    protected $description = 'Write a stored backup in plain form (decrypts a sealed one with this application\'s APP_KEY).';

    public function handle(Backups $backups): int
    {
        try {
            $path = $backups->plainCopy((string) $this->argument('file'), (string) $this->argument('to'), $this->option('files') ? 'files' : 'database');
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Written to {$path} (owner-only). Copy it over the database, or open it, then delete it.");

        return self::SUCCESS;
    }
}
