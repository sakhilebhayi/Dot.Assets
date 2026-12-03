<?php

namespace Tests\Feature\Access;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real concurrency: several PHP processes write to the same SQLite file at once. The chain must come out with every entry, a gapless sequence and a valid
 * hash chain: two writers can never both extend the same head. (PostgreSQL takes the same lock with FOR UPDATE; CI runs the suite there too.)
 */
class AuditConcurrencyTest extends TestCase
{
    public function test_parallel_writers_produce_one_unbroken_chain(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Runs against a throwaway SQLite file.');
        }

        $dir = sys_get_temp_dir().'/assets-audit-'.uniqid();
        File::makeDirectory($dir);
        $db = $dir.'/audit.sqlite';
        touch($db);
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'DB_TRANSACTION_MODE' => 'IMMEDIATE'];

        try {
            $migrate = new Process([PHP_BINARY, 'artisan', 'migrate', '--force'], base_path(), $env);
            $migrate->mustRun();

            $code = 'for ($i = 0; $i < 12; $i++) { app(App\Services\Audit\AuditLog::class)->record("burst", ["organisation_id" => 7, "after" => ["n" => $i]]); }';
            $processes = [];

            for ($p = 0; $p < 6; $p++) {
                $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute', $code], base_path(), $env);
                $process->start();
                $processes[] = $process;
            }

            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
            }

            $verify = new Process([PHP_BINARY, 'artisan', 'assets:audit-verify', '7'], base_path(), $env);
            $verify->run();

            $this->assertSame(0, $verify->getExitCode(), $verify->getOutput());
            $this->assertStringContainsString('All 72 entries are intact', $verify->getOutput());
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
