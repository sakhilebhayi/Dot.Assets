<?php

namespace App\Services\Operations;

use App\Services\Audit\AuditLog;
use App\Support\OperatorAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;

/**
 * Backups of the SQLite database (spec section 49), taken by the application itself so there is a copy that can be PROVEN before the day it is needed.
 *
 *  take():       `VACUUM INTO` a timestamped file (a consistent copy while the site is live), `integrity_check` on the copy, and a manifest: the file's hash and size, the
 *                row count of every table, the head of every audit chain, and the list of private files with their sizes. The newest `backup_keep` are kept.
 *  restoreTest(): restores a copy into a temporary database, never the live one, and checks the file hash against the manifest, `integrity_check`, every table's row count
 *                against the manifest, and every audit chain link by link, then its head against the manifest. A copy that fails raises a critical alert.
 *
 * What this is NOT: an off-host copy. A backup on the same server dies with the server. Copying the `backups/` folder somewhere else is an owner item (docs/ops/backup-restore.md).
 * PostgreSQL has no equivalent here: the host's pg_dump is the backup there.
 */
class Backups
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return array{file: string, bytes: int, integrity: string, tables: int, files: int} */
    public function take(?CarbonImmutable $now = null): array
    {
        $this->requireSqlite();
        $now ??= CarbonImmutable::now();
        $disk = Storage::disk(config('assets.operations.backup_disk'));
        $dir = trim((string) config('assets.operations.backup_directory'), '/');
        $name = 'assets-'.$now->utc()->format('Ymd-His').'.sqlite';
        $disk->makeDirectory($dir);
        $path = $disk->path("{$dir}/{$name}");

        if (is_file($path)) {
            throw new RuntimeException('A backup with that name already exists.');
        }

        DB::statement('VACUUM INTO '.DB::getPdo()->quote($path));

        $integrity = $this->integrity($path);
        $counts = $this->countTables($path);
        $manifest = [
            'created_at' => $now->utc()->toIso8601String(), 'file' => $name, 'sha256' => hash_file('sha256', $path), 'bytes' => filesize($path), 'integrity' => $integrity,
            'tables' => $counts, 'chains' => $this->chainHeads($path), 'files' => $this->fileList(),
        ];
        $disk->put("{$dir}/{$name}.manifest.json", (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->prune($dir);

        if ($integrity !== 'ok') {
            OperatorAlert::raise('A backup did not pass its integrity check', "The backup {$name} reported: {$integrity}.");
        }

        return ['file' => $name, 'bytes' => (int) $manifest['bytes'], 'integrity' => $integrity, 'tables' => count($counts), 'files' => count($manifest['files'])];
    }

    /**
     * @return array{file: string, ok: bool, checks: list<array{name: string, ok: bool, detail: string}>, at: string}
     */
    public function restoreTest(?string $name = null): array
    {
        $this->requireSqlite();
        $disk = Storage::disk(config('assets.operations.backup_disk'));
        $dir = trim((string) config('assets.operations.backup_directory'), '/');
        $name ??= $this->newest()['file'] ?? throw new RuntimeException('There is no backup to test.');
        $name = basename($name);

        if (! $disk->exists("{$dir}/{$name}") || ! $disk->exists("{$dir}/{$name}.manifest.json")) {
            throw new RuntimeException('That backup, or its manifest, is missing.');
        }

        $manifest = json_decode((string) $disk->get("{$dir}/{$name}.manifest.json"), true) ?: [];
        $temp = tempnam(sys_get_temp_dir(), 'assets-restore-');
        copy($disk->path("{$dir}/{$name}"), $temp);
        $checks = [];

        try {
            $hash = hash_file('sha256', $temp);
            $checks[] = ['name' => 'The file is the one that was backed up', 'ok' => hash_equals((string) ($manifest['sha256'] ?? ''), (string) $hash), 'detail' => 'Its hash '.(hash_equals((string) ($manifest['sha256'] ?? ''), (string) $hash) ? 'matches the manifest.' : 'does not match the manifest: the file has changed since it was taken.')];

            $integrity = $this->integrity($temp);
            $checks[] = ['name' => 'SQLite integrity check', 'ok' => $integrity === 'ok', 'detail' => $integrity];

            $counts = $this->countTables($temp);
            $diff = [];

            foreach ((array) ($manifest['tables'] ?? []) as $table => $n) {
                if (($counts[$table] ?? null) !== $n) {
                    $diff[] = "{$table} ".($counts[$table] ?? 'missing')." (expected {$n})";
                }
            }

            $checks[] = ['name' => 'Every table has the rows it had', 'ok' => $diff === [], 'detail' => $diff === [] ? count($counts).' tables match the manifest.' : 'Different: '.implode('; ', array_slice($diff, 0, 5))];

            $chain = $this->verifyChains($temp, (array) ($manifest['chains'] ?? []));
            $checks[] = ['name' => 'The audit chains are intact', 'ok' => $chain['ok'], 'detail' => $chain['detail']];
        } finally {
            @unlink($temp);
        }

        $ok = ! in_array(false, array_column($checks, 'ok'), true);
        $result = ['file' => $name, 'ok' => $ok, 'checks' => $checks, 'at' => CarbonImmutable::now()->utc()->toIso8601String()];
        $disk->put("{$dir}/last-restore-test.json", (string) json_encode($result, JSON_PRETTY_PRINT));

        if (! $ok) {
            OperatorAlert::raise('A backup failed its restore test', "The backup {$name} did not restore cleanly: ".implode('; ', array_map(fn ($c) => $c['name'].' ('.$c['detail'].')', array_filter($checks, fn ($c) => ! $c['ok']))));
        }

        return $result;
    }

    /** @return array{file: string, bytes: int, created_at: string}|null */
    public function newest(): ?array
    {
        return $this->list()[0] ?? null;
    }

    /** @return list<array{file: string, bytes: int, created_at: string}> newest first */
    public function list(): array
    {
        $disk = Storage::disk(config('assets.operations.backup_disk'));
        $dir = trim((string) config('assets.operations.backup_directory'), '/');
        $out = [];

        foreach ($disk->files($dir) as $path) {
            if (preg_match('/assets-(\d{8}-\d{6})\.sqlite$/', $path, $m)) {
                $out[] = ['file' => basename($path), 'bytes' => (int) $disk->size($path), 'created_at' => CarbonImmutable::createFromFormat('Ymd-His', $m[1], 'UTC')->toIso8601String()];
            }
        }

        usort($out, fn ($a, $b) => strcmp($b['file'], $a['file']));

        return $out;
    }

    /** @return array{file: string, ok: bool, checks: list<array{name: string, ok: bool, detail: string}>, at: string}|null */
    public function lastRestoreTest(): ?array
    {
        $disk = Storage::disk(config('assets.operations.backup_disk'));
        $path = trim((string) config('assets.operations.backup_directory'), '/').'/last-restore-test.json';

        return $disk->exists($path) ? json_decode((string) $disk->get($path), true) : null;
    }

    private function prune(string $dir): void
    {
        $disk = Storage::disk(config('assets.operations.backup_disk'));

        foreach (array_slice($this->list(), max(1, (int) config('assets.operations.backup_keep', 14))) as $old) {
            $disk->delete(["{$dir}/{$old['file']}", "{$dir}/{$old['file']}.manifest.json"]);
        }
    }

    private function requireSqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Application backups are for SQLite. On PostgreSQL the host takes the backup with pg_dump.');
        }
    }

    private function open(string $path): PDO
    {
        $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return $pdo;
    }

    private function integrity(string $path): string
    {
        try {
            return (string) $this->open($path)->query('pragma integrity_check')->fetchColumn();
        } catch (\Throwable $e) {
            return 'The file could not be opened as a database ('.class_basename($e).').';
        }
    }

    /** @return array<string, int> */
    private function countTables(string $path): array
    {
        $pdo = $this->open($path);
        $counts = [];

        foreach ($pdo->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $counts[$table] = (int) $pdo->query('select count(*) from "'.str_replace('"', '""', $table).'"')->fetchColumn();
        }

        return $counts;
    }

    /** @return array<int, array{seq: int, hash: string}> chain => head */
    private function chainHeads(string $path): array
    {
        $pdo = $this->open($path);
        $heads = [];

        foreach ($pdo->query('select chain, head_seq, head_hash from audit_chains')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $heads[(int) $row['chain']] = ['seq' => (int) $row['head_seq'], 'hash' => (string) $row['head_hash']];
        }

        return $heads;
    }

    /** @return list<array{path: string, bytes: int}> */
    private function fileList(): array
    {
        $disk = Storage::disk(StorageUsage::DISK);
        $files = [];

        foreach (StorageUsage::FOLDERS as $folder) {
            $root = $folder === 'imports' ? trim((string) config('assets.import.directory'), '/') : $folder;

            foreach ($disk->allFiles($root) as $path) {
                $files[] = ['path' => $path, 'bytes' => (int) $disk->size($path)];
            }
        }

        return $files;
    }

    /**
     * Walk every audit chain on the COPY (the audit log reads the default connection, so it is pointed at the copy for the duration) and compare each head with the manifest.
     *
     * @param  array<int|string, array{seq: int, hash: string}>  $expected
     * @return array{ok: bool, detail: string}
     */
    private function verifyChains(string $path, array $expected): array
    {
        config(['database.connections.restore_test' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('restore_test');
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('restore_test');

        try {
            $chains = DB::table('audit_chains')->orderBy('chain')->pluck('chain')->all();
            $checked = 0;

            foreach ($chains as $chain) {
                $verdict = $this->audit->verify($chain === 0 ? null : (int) $chain);

                if (! $verdict['ok']) {
                    return ['ok' => false, 'detail' => "Chain {$chain}: {$verdict['message']}"];
                }

                $checked += $verdict['checked'];
                $head = DB::table('audit_chains')->where('chain', $chain)->first();
                $want = $expected[$chain] ?? $expected[(string) $chain] ?? null;

                if ($want !== null && ((int) $head->head_seq !== (int) $want['seq'] || $head->head_hash !== $want['hash'])) {
                    return ['ok' => false, 'detail' => "Chain {$chain} ends somewhere other than where the backup says it did."];
                }
            }

            return ['ok' => true, 'detail' => count($chains).' chains and '.$checked.' entries verified, every end matches the manifest.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'The chains could not be read ('.class_basename($e).').'];
        } finally {
            DB::setDefaultConnection($previous);
            DB::purge('restore_test');
        }
    }
}
