<?php

namespace Tests\Feature\Operations;

use App\Enums\Role;
use App\Models\CapacitySnapshot;
use App\Services\Operations\Backups;
use App\Services\Operations\Capacity;
use App\Support\BackupCipher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class CapacityBackupTest extends TestCase
{
    use BuildsSupport;

    // VACUUM INTO cannot run inside a transaction, which is what RefreshDatabase wraps a test in; the backup tests start from a freshly migrated database instead.
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        Storage::fake('local');
        // Some real history: a call and an asset write audit entries into the organisation's chain.
        $this->logCall();
        $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager));
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    /** Application backups are for SQLite (on PostgreSQL the commands refuse, which has its own test); CI runs the suite on both engines. */
    /** A manifest rewritten by someone who HAS the application's key (or by the application): signed again, so only the checks behind the signature are being tested. */
    private function resign(array $manifest): string
    {
        unset($manifest['signature']);
        $manifest['signature'] = BackupCipher::sign((string) json_encode(json_decode((string) json_encode($manifest), true), JSON_UNESCAPED_SLASHES));

        return (string) json_encode($manifest);
    }

    private function onlySqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Application backups are for SQLite.');
        }
    }

    public function test_on_postgresql_the_backup_refuses_and_says_what_to_use_instead(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('This is the PostgreSQL case.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pg_dump');
        app(Backups::class)->take();
    }

    // ---- capacity ------------------------------------------------------------------------------------------------

    public function test_a_snapshot_counts_every_table_and_is_one_row_a_day(): void
    {
        $capacity = app(Capacity::class);
        $first = $capacity->take(CarbonImmutable::parse('2026-12-01'));
        $again = $capacity->take(CarbonImmutable::parse('2026-12-01'));

        $this->assertSame($first->id, $again->id, 'the same day is the same row');
        $this->assertGreaterThan(0, $first->db_bytes);
        $this->assertGreaterThan(0, $first->tables['audit_entries']);
        $this->assertSame(DB::table('assets')->count(), $first->tables['assets']);
        $this->assertArrayNotHasKey('sqlite_sequence', $first->tables);
    }

    public function test_the_projection_needs_a_weeks_history_and_then_draws_a_straight_line(): void
    {
        $capacity = app(Capacity::class);
        $this->assertNull($capacity->projection());

        $make = fn (int $daysAgo, int $db, int $files) => CapacitySnapshot::query()->create(['taken_on' => CarbonImmutable::today()->subDays($daysAgo)->toDateString(), 'db_bytes' => $db, 'wal_bytes' => 0, 'storage_bytes' => $files, 'tables' => []]);

        $make(3, 1200, 0);
        $make(0, 5000, 1000);
        $this->assertNull($capacity->projection(), 'three days apart: not enough');

        $make(40, 1000, 0);
        $p = $capacity->projection();

        $this->assertEquals(125.0, $p['per_day_bytes']);
        $this->assertSame(6000 + 125 * 90, $p['in_90_days_bytes']);
    }

    public function test_old_snapshots_are_pruned_past_the_keep_period(): void
    {
        CapacitySnapshot::query()->create(['taken_on' => CarbonImmutable::today()->subDays(900)->toDateString(), 'db_bytes' => 1, 'wal_bytes' => 0, 'storage_bytes' => 0, 'tables' => []]);
        CapacitySnapshot::query()->create(['taken_on' => CarbonImmutable::today()->subDays(10)->toDateString(), 'db_bytes' => 1, 'wal_bytes' => 0, 'storage_bytes' => 0, 'tables' => []]);

        $this->assertSame(1, app(Capacity::class)->prune());
        $this->assertSame(1, CapacitySnapshot::query()->count());
    }

    // ---- backups -------------------------------------------------------------------------------------------------

    public function test_a_backup_is_taken_proven_and_listed(): void
    {
        $this->onlySqlite();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));

        $this->assertSame('assets-20261207-021000.sqlite', $taken['file']);
        $this->assertSame('ok', $taken['integrity']);
        Storage::disk('local')->assertExists('backups/assets-20261207-021000.sqlite.manifest.json');

        $result = app(Backups::class)->restoreTest();

        $this->assertTrue($result['ok'], json_encode($result['checks']));
        $this->assertCount(6, $result['checks']);
        $this->assertSame('assets-20261207-021000.sqlite', app(Backups::class)->list()[0]['file']);
        $this->assertTrue(app(Backups::class)->lastRestoreTest()['ok']);
    }

    // ---- EA round 2: the private files, permissions and encryption ----------------------------------------------

    private function putPrivateFiles(): void
    {
        Storage::disk('local')->put('documents/1/contract.pdf', '%PDF-1.4 a contract');
        Storage::disk('local')->put('verification/photos/scan.jpg', 'jpeg bytes');
    }

    public function test_the_private_files_are_in_the_backup_and_the_restore_test_proves_them(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $manifest = json_decode((string) Storage::disk('local')->get('backups/'.$taken['file'].'.manifest.json'), true);

        $this->assertSame(2, $taken['files']);
        $this->assertSame($taken['file'].'.files.zip', $manifest['files_archive']['file']);
        Storage::disk('local')->assertExists('backups/'.$taken['file'].'.files.zip');

        $result = app(Backups::class)->restoreTest();
        $this->assertTrue($result['ok'], json_encode($result['checks']));
        $this->assertStringContainsString('2 files', (string) end($result['checks'])['detail']);
    }

    public function test_a_lost_or_changed_private_file_archive_fails_the_restore_test(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        Storage::disk('local')->delete('backups/'.$taken['file'].'.files.zip');

        $result = app(Backups::class)->restoreTest($taken['file']);

        $this->assertFalse($result['ok']);
        $this->assertFalse(end($result['checks'])['ok']);
    }

    public function test_backup_files_are_readable_by_the_owner_only(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));

        foreach (['', '.manifest.json', '.files.zip'] as $suffix) {
            $this->assertSame('0600', substr(sprintf('%o', fileperms(Storage::disk('local')->path('backups/'.$taken['file'].$suffix))), -4), "the backup file {$suffix} is private to its owner");
        }
    }

    public function test_an_encrypted_backup_is_unreadable_as_a_database_and_restores_with_the_application_key(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        config(['assets.operations.backup_encrypt' => true]);

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $path = Storage::disk('local')->path('backups/'.$taken['file']);

        $this->assertStringNotContainsString('SQLite format 3', (string) file_get_contents($path, false, null, 0, 64), 'what is stored is not a plain database');
        $this->assertStringNotContainsString('a contract', (string) file_get_contents(Storage::disk('local')->path('backups/'.$taken['file'].'.files.zip')));

        $result = app(Backups::class)->restoreTest();
        $this->assertTrue($result['ok'], json_encode($result['checks']));

        // A different key cannot open it.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $wrong = app(Backups::class)->restoreTest($taken['file']);
        $this->assertFalse($wrong['ok']);
    }

    public function test_the_restore_test_never_touches_the_live_database_or_leaves_its_connection_behind(): void
    {
        $this->onlySqlite();

        $before = DB::table('audit_entries')->count();
        $default = DB::getDefaultConnection();
        app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        app(Backups::class)->restoreTest();

        $this->assertSame($before, DB::table('audit_entries')->count());
        $this->assertSame($default, DB::getDefaultConnection());
    }

    public function test_a_changed_file_fails_the_hash_check(): void
    {
        $this->onlySqlite();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        file_put_contents(Storage::disk('local')->path('backups/'.$taken['file']), 'tampered', FILE_APPEND);

        $result = app(Backups::class)->restoreTest($taken['file']);

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['checks'][0]['ok'], 'the manifest itself is untouched');
        $this->assertFalse($result['checks'][1]['ok']);
    }

    public function test_a_copy_whose_audit_chain_was_edited_fails_even_when_the_hash_is_made_to_match(): void
    {
        $this->onlySqlite();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $path = Storage::disk('local')->path('backups/'.$taken['file']);

        // The attacker drops the append-only triggers on the COPY, rewrites an entry and then fixes the manifest's hash so the file looks untouched.
        $pdo = new PDO('sqlite:'.$path);
        foreach ($pdo->query("select name from sqlite_master where type = 'trigger' and tbl_name = 'audit_entries'")->fetchAll(PDO::FETCH_COLUMN) as $trigger) {
            $pdo->exec('drop trigger "'.$trigger.'"');
        }
        $pdo->exec("update audit_entries set reason = 'edited later' where id = (select min(id) from audit_entries)");
        unset($pdo);

        $manifestPath = 'backups/'.$taken['file'].'.manifest.json';
        $manifest = json_decode(Storage::disk('local')->get($manifestPath), true);
        $manifest['sha256'] = hash_file('sha256', $path);
        Storage::disk('local')->put($manifestPath, $this->resign($manifest));

        $result = app(Backups::class)->restoreTest($taken['file']);

        $this->assertFalse($result['ok']);
        $chain = collect($result['checks'])->firstWhere('name', 'The audit chains are intact');
        $this->assertFalse($chain['ok']);
        $this->assertStringContainsString('changed since it was written', $chain['detail']);
    }

    public function test_a_copy_missing_rows_fails_the_table_check(): void
    {
        $this->onlySqlite();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $path = Storage::disk('local')->path('backups/'.$taken['file']);
        $pdo = new PDO('sqlite:'.$path);
        $pdo->exec('pragma foreign_keys = off');
        $pdo->exec('delete from support_calls');
        unset($pdo);

        $manifestPath = 'backups/'.$taken['file'].'.manifest.json';
        $manifest = json_decode(Storage::disk('local')->get($manifestPath), true);
        $manifest['sha256'] = hash_file('sha256', $path);
        Storage::disk('local')->put($manifestPath, json_encode($manifest));

        $result = app(Backups::class)->restoreTest($taken['file']);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('support_calls', collect($result['checks'])->firstWhere('name', 'Every table has the rows it had')['detail']);
    }

    public function test_only_the_newest_backups_are_kept(): void
    {
        $this->onlySqlite();

        config(['assets.operations.backup_keep' => 2]);

        foreach (['2026-12-05', '2026-12-06', '2026-12-07'] as $day) {
            app(Backups::class)->take(CarbonImmutable::parse($day.' 02:10', 'UTC'));
        }

        $this->assertSame(['assets-20261207-021000.sqlite', 'assets-20261206-021000.sqlite'], array_column(app(Backups::class)->list(), 'file'));
        Storage::disk('local')->assertMissing('backups/assets-20261205-021000.sqlite.manifest.json');
    }

    public function test_testing_a_backup_that_is_not_there_says_so(): void
    {
        $this->expectException(RuntimeException::class);
        app(Backups::class)->restoreTest('assets-19990101-000000.sqlite');
    }

    public function test_the_commands_take_and_verify_a_backup(): void
    {
        $this->onlySqlite();

        $this->artisan('assets:backup')->expectsOutputToContain('integrity: ok')->assertSuccessful();
        $this->artisan('assets:backup-verify')->expectsOutputToContain('PASSED')->assertSuccessful();
        $this->artisan('assets:capacity-snapshot')->assertSuccessful();
    }

    // ---- Round 3 review: a stranger can restore from the commands and the docs alone ------------------------------------

    /** @return array<string, array{0: bool}> */
    public static function sealedOrNot(): array
    {
        return ['plain backup' => [false], 'sealed backup' => [true]];
    }

    #[DataProvider('sealedOrNot')]
    public function test_the_drill_restores_the_files_and_the_database_from_the_commands_alone(bool $sealed): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        config(['assets.operations.backup_encrypt' => $sealed]);

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $drill = sys_get_temp_dir().'/assets-drill-'.bin2hex(random_bytes(4));
        mkdir($drill);

        // 1. the database copy, in plain form, opens as SQLite and has the register in it
        $this->artisan('assets:backup-decrypt', ['file' => $taken['file'], 'to' => $drill.'/restored.sqlite'])->assertSuccessful();
        $pdo = new PDO('sqlite:'.$drill.'/restored.sqlite');
        $this->assertSame('ok', $pdo->query('pragma integrity_check')->fetchColumn());
        $this->assertGreaterThan(0, (int) $pdo->query('select count(*) from assets')->fetchColumn());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($drill.'/restored.sqlite')), -4));

        // it will not overwrite something that is already there
        $this->artisan('assets:backup-decrypt', ['file' => $taken['file'], 'to' => $drill.'/restored.sqlite'])->assertFailed();

        // 2. the private files come back under a drill directory, each as it was
        $this->artisan('assets:backup-restore-files', ['--to' => $drill.'/files'])->assertSuccessful();
        $this->assertSame('%PDF-1.4 a contract', file_get_contents($drill.'/files/documents/1/contract.pdf'));
        $this->assertSame('jpeg bytes', file_get_contents($drill.'/files/verification/photos/scan.jpg'));

        // 3. restoring again onto the live disk with the files missing puts them back; with the files present and identical it changes nothing
        Storage::disk('local')->delete('documents/1/contract.pdf');
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file']])->assertSuccessful();
        $this->assertSame('%PDF-1.4 a contract', Storage::disk('local')->get('documents/1/contract.pdf'));
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file']])->expectsOutputToContain('0 files restored, 2 already there')->assertSuccessful();

        // 4. a different file in the way is refused unless forced
        Storage::disk('local')->put('documents/1/contract.pdf', 'someone changed it');
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file']])->assertFailed();
        $this->assertSame('someone changed it', Storage::disk('local')->get('documents/1/contract.pdf'));
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file'], '--force' => true])->assertSuccessful();
        $this->assertSame('%PDF-1.4 a contract', Storage::disk('local')->get('documents/1/contract.pdf'));

        // 5. a sealed archive can also be written plain for hand inspection
        $this->artisan('assets:backup-decrypt', ['file' => $taken['file'], 'to' => $drill.'/files.zip', '--files' => true])->assertSuccessful();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($drill.'/files.zip') === true);
        $this->assertSame(2, $zip->numFiles);
        $zip->close();
    }

    public function test_a_changed_archive_is_refused_before_anything_is_written(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        file_put_contents(Storage::disk('local')->path('backups/'.$taken['file'].'.files.zip'), 'tampered', FILE_APPEND);
        Storage::disk('local')->delete('documents/1/contract.pdf');

        $this->artisan('assets:backup-restore-files', ['file' => $taken['file']])->assertFailed();
        Storage::disk('local')->assertMissing('documents/1/contract.pdf');
    }

    public function test_an_entry_the_manifest_does_not_list_or_that_leaves_the_folders_is_never_written(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $manifestPath = 'backups/'.$taken['file'].'.manifest.json';
        $manifest = json_decode((string) Storage::disk('local')->get($manifestPath), true);

        // a manifest that lists a path outside the allowed folders (as a crafted backup might)
        $manifest['files'][] = ['path' => '../outside.txt', 'bytes' => 1, 'disk' => 'local', 'sha256' => hash('sha256', 'x')];
        $manifest['files'][] = ['path' => 'app/Providers/AppServiceProvider.php', 'bytes' => 1, 'disk' => 'local', 'sha256' => hash('sha256', 'x')];
        Storage::disk('local')->put($manifestPath, $this->resign($manifest));

        $drill = sys_get_temp_dir().'/assets-drill-'.bin2hex(random_bytes(4));
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file'], '--to' => $drill])->assertFailed();

        $this->assertFileDoesNotExist(dirname($drill).'/outside.txt');
        $this->assertFileDoesNotExist($drill.'/app/Providers/AppServiceProvider.php');
        $this->assertFileExists($drill.'/documents/1/contract.pdf', 'the good files are still restored');
    }

    public function test_a_manifest_that_was_edited_or_made_with_another_key_is_refused_with_a_plain_reason(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $manifestPath = 'backups/'.$taken['file'].'.manifest.json';
        $manifest = json_decode((string) Storage::disk('local')->get($manifestPath), true);
        $this->assertNotEmpty($manifest['signature']);

        // Somebody who can write to the folder adds a file to the list without the key.
        $edited = $manifest;
        $edited['files'][] = ['path' => 'documents/1/planted.pdf', 'bytes' => 1, 'disk' => 'local', 'sha256' => hash('sha256', 'x')];
        Storage::disk('local')->put($manifestPath, json_encode($edited));
        $drill = sys_get_temp_dir().'/assets-drill-'.bin2hex(random_bytes(4));
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file'], '--to' => $drill])->expectsOutputToContain('signature does not match')->assertFailed();
        $this->assertFileDoesNotExist($drill.'/documents/1/contract.pdf', 'nothing is written from a manifest that cannot be trusted');
        $this->assertFalse(app(Backups::class)->restoreTest($taken['file'])['ok']);

        // An untouched manifest read by an application with a different key.
        Storage::disk('local')->put($manifestPath, json_encode($manifest));
        $this->assertTrue(app(Backups::class)->restoreTest($taken['file'])['ok']);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $result = app(Backups::class)->restoreTest($taken['file']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('APP_KEY', $result['checks'][0]['detail']);
    }

    public function test_a_signed_manifest_that_names_a_disk_the_folder_does_not_live_on_is_refused(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $manifestPath = 'backups/'.$taken['file'].'.manifest.json';
        $manifest = json_decode((string) Storage::disk('local')->get($manifestPath), true);

        foreach ($manifest['files'] as $i => $file) {
            if ($file['path'] === 'documents/1/contract.pdf') {
                $manifest['files'][$i]['disk'] = 'public';
            }
        }

        Storage::disk('local')->put($manifestPath, $this->resign($manifest));
        $drill = sys_get_temp_dir().'/assets-drill-'.bin2hex(random_bytes(4));
        $result = app(Backups::class)->restoreFiles($taken['file']);

        $this->assertContains('documents/1/contract.pdf (a disk a backup may not restore to)', $result['refused']);
        $this->assertFileDoesNotExist(Storage::disk('public')->path('documents/1/contract.pdf'));
        $this->assertNotEmpty($drill);
    }

    public function test_a_file_that_vanishes_while_the_archive_is_made_is_left_out_of_the_manifest_not_reported_missing(): void
    {
        $this->onlySqlite();
        $this->putPrivateFiles();
        Storage::disk('local')->put('documents/2/gone.pdf', '%PDF gone');

        // The listing sees gone.pdf; it is removed before it is archived.
        $listed = new \ReflectionMethod(Backups::class, 'fileList');
        $archive = new \ReflectionMethod(Backups::class, 'archiveFiles');
        $backups = app(Backups::class);
        $files = $listed->invoke($backups);
        $this->assertCount(3, $files);
        Storage::disk('local')->delete('documents/2/gone.pdf');
        $target = sys_get_temp_dir().'/assets-vanish-'.bin2hex(random_bytes(4)).'.zip';
        $archive->invokeArgs($backups, [&$files, $target]);

        $this->assertCount(2, $files, 'the vanished file is not in the manifest list');
        $this->assertNotContains('documents/2/gone.pdf', array_column($files, 'path'));
        @unlink($target);
    }

    public function test_the_imports_on_a_separate_import_disk_are_in_the_backup_too(): void
    {
        $this->onlySqlite();
        Storage::fake('imports-elsewhere');
        config(['assets.import.disk' => 'imports-elsewhere', 'assets.import.directory' => 'imports']);
        Storage::disk('imports-elsewhere')->put('imports/batch-1.csv', 'a,b');
        $this->putPrivateFiles();

        $taken = app(Backups::class)->take(CarbonImmutable::parse('2026-12-07 02:10', 'UTC'));
        $manifest = json_decode((string) Storage::disk('local')->get('backups/'.$taken['file'].'.manifest.json'), true);

        $this->assertSame(3, $taken['files']);
        $this->assertContains('imports-elsewhere', array_column($manifest['files'], 'disk'));

        Storage::disk('imports-elsewhere')->delete('imports/batch-1.csv');
        $this->artisan('assets:backup-restore-files', ['file' => $taken['file']])->assertSuccessful();
        $this->assertSame('a,b', Storage::disk('imports-elsewhere')->get('imports/batch-1.csv'), 'it went back to the disk it came from');
    }

    public function test_a_backup_set_bigger_than_the_free_space_says_so(): void
    {
        $this->onlySqlite();
        Storage::disk('local')->makeDirectory('backups');
        $method = new \ReflectionMethod(Backups::class, 'spaceWarnings');

        $none = $method->invoke(app(Backups::class), Storage::disk('local')->path('backups'), 1000, 1);
        $some = $method->invoke(app(Backups::class), Storage::disk('local')->path('backups'), PHP_INT_MAX / 4, 1);

        $this->assertSame([], $none);
        $this->assertNotSame([], $some);
        $this->assertStringContainsString('free where the backups are kept', $some[0]);
    }
}
