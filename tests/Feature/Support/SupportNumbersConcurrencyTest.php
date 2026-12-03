<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real concurrency: six PHP processes log calls into the same SQLite file at once. Every call must get its own reference and the numbers must run 1..30 with no gap
 * and no duplicate, because each number is taken inside the transaction that creates the call. (PostgreSQL takes the same row lock with FOR UPDATE; CI runs the suite there too.)
 */
class SupportNumbersConcurrencyTest extends TestCase
{
    public function test_parallel_requests_never_share_or_skip_a_reference(): void
    {
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Runs against a throwaway SQLite file.');
        }

        $dir = sys_get_temp_dir().'/assets-support-'.uniqid();
        File::makeDirectory($dir);
        $db = $dir.'/support.sqlite';
        touch($db);
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'DB_TRANSACTION_MODE' => 'IMMEDIATE', 'DB_BUSY_TIMEOUT' => '20000'];

        try {
            (new Process([PHP_BINARY, 'artisan', 'migrate', '--force'], base_path(), $env))->mustRun();

            $seed = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute', '$u = App\Models\User::factory()->create(["email_verified_at" => now()]); $t = App\Models\Team::query()->forceCreate(["user_id" => $u->id, "name" => "C", "personal_team" => false]); echo "IDS:".$t->id.",".$u->id;'], base_path(), $env);
            $seed->mustRun();
            preg_match('/IDS:(\d+),(\d+)/', $seed->getOutput(), $m);
            [$team, $user] = [(int) $m[1], (int) $m[2]];

            $code = "App\\Support\\CurrentOrganisation::run({$team}, function () { \$u = App\\Models\\User::find({$user}); for (\$i = 0; \$i < 5; \$i++) { app(App\\Services\\Support\\SupportCalls::class)->create(\$u, ['kind' => 'incident', 'category' => 'other', 'title' => 'Burst', 'description' => 'Burst', 'impact' => 3, 'urgency' => 3]); } });";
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

            $read = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute', 'echo "REFS:".implode(",", Illuminate\Support\Facades\DB::table("support_calls")->orderBy("reference")->pluck("reference")->all());'], base_path(), $env);
            $read->mustRun();
            preg_match('/REFS:(\S+)/', $read->getOutput(), $r);
            $expected = implode(',', array_map(fn (int $n) => sprintf('CALL-%06d', $n), range(1, 30)));

            $this->assertSame($expected, $r[1]);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
