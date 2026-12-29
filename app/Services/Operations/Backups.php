<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Services\Audit\AuditLog;
use App\Support\BackupCipher;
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
 * No other database has an equivalent here: the host's mariadb-dump or pg_dump is the backup there.
 */
class Backups
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return array{file: string, bytes: int, integrity: string, tables: int, files: int, warnings: list<string>} */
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
        @chmod($path, 0600);

        $integrity = $this->integrity($path);
        $counts = $this->countTables($path);
        $chains = $this->chainHeads($path);
        $files = $this->fileList();
        $archive = $this->archiveFiles($files, $disk->path("{$dir}/{$name}.files.zip"));
        $encrypted = BackupCipher::enabled();

        // The copy is proven while it is still plain; what is stored (and hashed) is the encrypted file when encryption is on.
        if ($encrypted) {
            $sealed = $path.'.sealed';
            BackupCipher::encryptFile($path, $sealed);
            @unlink($path);
            rename($sealed, $path);

            if ($archive !== null) {
                $sealedArchive = $archive['path'].'.sealed';
                BackupCipher::encryptFile($archive['path'], $sealedArchive);
                @unlink($archive['path']);
                rename($sealedArchive, $archive['path']);
            }
        }

        if ($archive !== null) {
            @chmod($archive['path'], 0600);
        }

        $manifest = [
            'created_at' => $now->utc()->toIso8601String(), 'file' => $name, 'sha256' => hash_file('sha256', $path), 'bytes' => filesize($path), 'integrity' => $integrity,
            'encrypted' => $encrypted, 'tables' => $counts, 'chains' => $chains, 'files' => $files,
            'files_archive' => $archive === null ? null : ['file' => basename($archive['path']), 'sha256' => hash_file('sha256', $archive['path']), 'bytes' => filesize($archive['path'])],
        ];
        $manifest['signature'] = $this->signature($manifest);
        $disk->put("{$dir}/{$name}.manifest.json", (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($disk->path("{$dir}/{$name}.manifest.json"), 0600);
        $this->prune($dir);
        $warnings = $this->spaceWarnings($disk->path($dir), (int) $manifest['bytes'] + (int) ($manifest['files_archive']['bytes'] ?? 0), $archive === null ? 0 : 1);

        foreach ($warnings as $warning) {
            OperatorAlert::raise('A backup is running short of space', $warning);
        }

        if ($integrity !== 'ok') {
            OperatorAlert::raise('A backup did not pass its integrity check', "The backup {$name} reported: {$integrity}.");
        }

        return ['file' => $name, 'bytes' => (int) $manifest['bytes'], 'integrity' => $integrity, 'tables' => count($counts), 'files' => count($manifest['files']), 'warnings' => $warnings];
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
        @chmod($temp, 0600);
        $checks = [];
        $plain = null;
        $problem = $this->manifestProblem($manifest);
        $checks[] = ['name' => 'The manifest is the one this application wrote', 'ok' => $problem === null, 'detail' => $problem ?? 'Its signature matches this application\'s key.'];

        try {
            $hash = hash_file('sha256', $temp);
            $checks[] = ['name' => 'The file is the one that was backed up', 'ok' => hash_equals((string) ($manifest['sha256'] ?? ''), (string) $hash), 'detail' => 'Its hash '.(hash_equals((string) ($manifest['sha256'] ?? ''), (string) $hash) ? 'matches the manifest.' : 'does not match the manifest: the file has changed since it was taken.')];

            if (! empty($manifest['encrypted'])) {
                $plain = tempnam(sys_get_temp_dir(), 'assets-restore-plain-');

                try {
                    BackupCipher::decryptFile($temp, $plain);
                    $checks[] = ['name' => 'The encrypted copy opens with this application\'s key', 'ok' => true, 'detail' => 'It decrypted.'];
                } catch (\Throwable $e) {
                    $checks[] = ['name' => 'The encrypted copy opens with this application\'s key', 'ok' => false, 'detail' => $e->getMessage()];
                    @unlink($plain);
                    $plain = null;
                }

                if ($plain === null) {
                    throw new RuntimeException('encrypted copy unreadable');
                }

                @unlink($temp);
                $temp = $plain;
            }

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
            $checks[] = $this->checkFilesArchive($disk->path($dir), $manifest);
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'encrypted copy unreadable') {
                throw $e;
            }
        } finally {
            @unlink($temp);

            if ($plain !== null) {
                @unlink($plain);
            }
        }

        $ok = ! in_array(false, array_column($checks, 'ok'), true);
        $result = ['file' => $name, 'ok' => $ok, 'checks' => $checks, 'at' => CarbonImmutable::now()->utc()->toIso8601String()];
        $disk->put("{$dir}/last-restore-test.json", (string) json_encode($result, JSON_PRETTY_PRINT));

        if (! $ok) {
            OperatorAlert::raise('A backup failed its restore test', "The backup {$name} did not restore cleanly: ".implode('; ', array_map(fn ($c) => $c['name'].' ('.$c['detail'].')', array_filter($checks, fn ($c) => ! $c['ok']))));
        }

        return $result;
    }

    /**
     * Every backup is a full copy of the database and of every private file, and the newest N are kept, so the folder can hold N times the data. Say so when the disk
     * could not take another few sets (round 3 review O2). Free space is the disk the backups are on.
     *
     * @return list<string>
     */
    private function spaceWarnings(string $directory, int $setBytes, int $hasFiles): array
    {
        $free = @disk_free_space($directory);
        $held = 0;

        foreach (glob($directory.'/assets-*') ?: [] as $file) {
            $held += is_file($file) ? (int) filesize($file) : 0;
        }

        $warnings = [];
        $mb = fn (int|float $bytes): string => number_format($bytes / 1048576, 1, '.', ' ').' MB';

        if ($free !== false && $setBytes > 0 && $free < 3 * $setBytes) {
            $warnings[] = 'Only '.$mb($free).' is free where the backups are kept, and one backup set (the database'.($hasFiles === 1 ? ' and the private files' : '').') is '.$mb($setBytes).'. Free some space or move the backups to a bigger disk before the next one fails.';
        }

        $keep = max(1, (int) config('assets.operations.backup_keep', 14));

        if ($free !== false && $held > 0 && $free < $held / $keep * 3) {
            $warnings[] = 'The '.$keep.' backups kept hold '.$mb($held).' and the disk has '.$mb($free).' free.';
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Put one stored backup file back in plain form, ready to copy over the live database (or to open). A sealed (encrypted) copy needs the same APP_KEY the
     * backup was taken with. The stored file's hash is checked against the manifest first, so a damaged copy is refused rather than half restored.
     *
     * @param  'database'|'files'  $which
     */
    public function plainCopy(string $name, string $target, string $which = 'database'): string
    {
        [$stored, $manifest] = $this->storedFile($name, $which);

        if (file_exists($target)) {
            throw new RuntimeException('Something is already at '.$target.'. Choose a path that does not exist.');
        }

        if (! empty($manifest['encrypted'])) {
            BackupCipher::decryptFile($stored, $target);
        } elseif (! copy($stored, $target)) {
            throw new RuntimeException('The backup could not be copied to '.$target.'.');
        }

        @chmod($target, 0600);

        return $target;
    }

    /**
     * Restore the private files from a backup's archive. Only files the manifest lists are written, each checked against its hash and against the folders a backup
     * may hold (no path can leave them); an existing file with the same content is left alone and a different one is only replaced with $force.
     *
     * @param  string|null  $root  put everything under this directory instead of the disks it came from (a drill, or a staging copy)
     * @return array{restored: int, unchanged: int, refused: list<string>, root: string|null}
     */
    public function restoreFiles(string $name, ?string $root = null, bool $force = false): array
    {
        [$stored, $manifest] = $this->storedFile($name, 'files');
        $listed = (array) ($manifest['files'] ?? []);
        $temp = null;
        $plain = $stored;

        try {
            if (! empty($manifest['encrypted'])) {
                $temp = tempnam(sys_get_temp_dir(), 'assets-restore-files-');
                BackupCipher::decryptFile($stored, $temp);
                $plain = $temp;
            }

            $zip = new \ZipArchive;

            if ($zip->open($plain) !== true) {
                throw new RuntimeException('The files archive could not be opened.');
            }

            $allowed = array_map(fn (string $folder): string => $folder === 'imports' ? trim((string) config('assets.import.directory'), '/') : $folder, StorageUsage::FOLDERS);
            $result = ['restored' => 0, 'unchanged' => 0, 'refused' => [], 'root' => $root];

            foreach ($listed as $file) {
                $path = (string) ($file['path'] ?? '');
                $top = explode('/', $path)[0];

                if ($path === '' || str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '/') || ! in_array($top, $allowed, true)) {
                    $result['refused'][] = $path.' (a path a backup may not hold)';

                    continue;
                }

                // The disk is read from the manifest, so it is only ever one of the two the application itself uses for that folder: a crafted manifest cannot send a file
                // to a public disk (round 4).
                $importTop = trim((string) config('assets.import.directory'), '/');
                $diskName = (string) ($file['disk'] ?? StorageUsage::DISK);
                $expectedDisk = $top === $importTop ? (string) config('assets.import.disk', StorageUsage::DISK) : StorageUsage::DISK;

                if ($diskName !== $expectedDisk) {
                    $result['refused'][] = $path.' (a disk a backup may not restore to)';

                    continue;
                }

                $stream = $zip->getStream($path);

                if ($stream === false) {
                    $result['refused'][] = $path.' (missing from the archive)';

                    continue;
                }

                $scratch = tempnam(sys_get_temp_dir(), 'assets-restore-one-');
                $out = fopen($scratch, 'wb');
                $context = hash_init('sha256');

                while (! feof($stream)) {
                    $chunk = (string) fread($stream, 1048576);
                    hash_update($context, $chunk);
                    fwrite($out, $chunk);
                }

                fclose($stream);
                fclose($out);

                if (! hash_equals((string) ($file['sha256'] ?? ''), hash_final($context))) {
                    @unlink($scratch);
                    $result['refused'][] = $path.' (does not match the hash it had)';

                    continue;
                }

                $destination = $root !== null ? rtrim($root, '/').'/'.$path : Storage::disk($diskName)->path($path);

                if (is_file($destination)) {
                    if (hash_equals((string) hash_file('sha256', $destination), (string) $file['sha256'])) {
                        @unlink($scratch);
                        $result['unchanged']++;

                        continue;
                    }

                    if (! $force) {
                        @unlink($scratch);
                        $result['refused'][] = $path.' (a different file is already there; use --force to replace it)';

                        continue;
                    }
                }

                if (! is_dir(dirname($destination))) {
                    mkdir(dirname($destination), 0700, true);
                }

                rename($scratch, $destination);
                @chmod($destination, 0600);
                $result['restored']++;
            }

            $zip->close();

            return $result;
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
    }

    /**
     * The stored file of a backup ('database' copy or 'files' archive) and its manifest, after the file's hash has been checked.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function storedFile(string $name, string $which): array
    {
        $disk = Storage::disk(config('assets.operations.backup_disk'));
        $dir = trim((string) config('assets.operations.backup_directory'), '/');
        $name = basename($name);

        if (! $disk->exists("{$dir}/{$name}.manifest.json")) {
            throw new RuntimeException('That backup, or its manifest, is missing.');
        }

        $manifest = json_decode((string) $disk->get("{$dir}/{$name}.manifest.json"), true) ?: [];

        if (($problem = $this->manifestProblem($manifest)) !== null) {
            throw new RuntimeException($problem);
        }

        $entry = $which === 'files' ? ($manifest['files_archive'] ?? null) : ['file' => $name, 'sha256' => $manifest['sha256'] ?? ''];

        if (! is_array($entry)) {
            throw new RuntimeException('This backup has no private files archive.');
        }

        $stored = $disk->path($dir.'/'.basename((string) $entry['file']));

        if (! is_file($stored) || ! hash_equals((string) $entry['sha256'], (string) hash_file('sha256', $stored))) {
            throw new RuntimeException('The stored file is missing or has changed since it was taken. Use an older backup.');
        }

        return [$stored, $manifest];
    }

    /** The signature of a manifest (everything but the signature itself), as written by take(). */
    private function signature(array $manifest): string
    {
        unset($manifest['signature']);

        return BackupCipher::sign((string) json_encode(json_decode((string) json_encode($manifest), true), JSON_UNESCAPED_SLASHES));
    }

    /** Why a manifest cannot be trusted, or null when it is signed by this application's key and unchanged. */
    private function manifestProblem(array $manifest): ?string
    {
        $given = (string) ($manifest['signature'] ?? '');

        if ($given === '') {
            return 'This backup\'s manifest carries no signature, so it cannot be trusted (it was taken before manifests were signed, or it was rewritten). Take a new backup.';
        }

        return hash_equals($this->signature($manifest), $given)
            ? null
            : 'The manifest\'s signature does not match: it has been changed, or this application\'s APP_KEY is not the one the backup was taken with.';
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
            $disk->delete(["{$dir}/{$old['file']}", "{$dir}/{$old['file']}.manifest.json", "{$dir}/{$old['file']}.files.zip"]);
        }
    }

    private function requireSqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException("Application backups are for SQLite. On any other database the host takes the backup with the database's own tool (mariadb-dump or pg_dump).");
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

    /**
     * Every private file with the disk it lives on: imports follow the configured import disk (round 3 review C2), the rest are on the private disk.
     *
     * @return list<array{path: string, bytes: int, disk: string}>
     */
    private function fileList(): array
    {
        $files = [];

        foreach (StorageUsage::FOLDERS as $folder) {
            $name = $folder === 'imports' ? (string) config('assets.import.disk', StorageUsage::DISK) : StorageUsage::DISK;
            $disk = Storage::disk($name);
            $root = $folder === 'imports' ? trim((string) config('assets.import.directory'), '/') : $folder;

            foreach ($disk->allFiles($root) as $path) {
                $files[] = ['path' => $path, 'bytes' => (int) $disk->size($path), 'disk' => $name];
            }
        }

        return $files;
    }

    /**
     * Every private file (documents, imports, scan and condition photos) in one archive beside the database copy, so a restore does not lose them (EA round 2).
     * Each file is listed in the manifest with its own hash.
     *
     * @param  list<array{path: string, bytes: int, disk?: string, sha256?: string}>  $files
     * @return array{path: string}|null null when there are no files
     */
    private function archiveFiles(array &$files, string $target): ?array
    {
        if ($files === []) {
            return null;
        }

        $zip = new \ZipArchive;

        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The private files could not be archived.');
        }

        $kept = [];

        foreach ($files as $file) {
            $disk = Storage::disk($file['disk'] ?? StorageUsage::DISK);
            $absolute = $disk->path($file['path']);

            // A file can vanish between the listing and now (a person removed a document, a clean-up ran). It is left out of the archive AND the manifest,
            // so the restore test does not report a file that was never copied (round 3 review).
            $hash = is_file($absolute) ? hash_file('sha256', $absolute) : false;

            if ($hash === false || ! $zip->addFile($absolute, $file['path'])) {
                continue;
            }

            $zip->setCompressionName($file['path'], \ZipArchive::CM_STORE);
            $kept[] = $file + ['sha256' => $hash];
        }

        $files = $kept;

        if ($kept === []) {
            $zip->close();
            @unlink($target);

            return null;
        }

        $zip->close();

        return ['path' => $target];
    }

    /**
     * Restore test for the private files: the archive is the one that was taken, and every file in the manifest is in it with the hash it had.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{name: string, ok: bool, detail: string}
     */
    private function checkFilesArchive(string $directory, array $manifest): array
    {
        $name = 'The private files (documents, imports, photos) are all there';
        $listed = (array) ($manifest['files'] ?? []);
        $archive = $manifest['files_archive'] ?? null;

        if ($listed === [] && $archive === null) {
            return ['name' => $name, 'ok' => true, 'detail' => 'There were no private files when this backup was taken.'];
        }

        if (! is_array($archive)) {
            return ['name' => $name, 'ok' => false, 'detail' => 'This backup lists '.count($listed).' private files but did not archive them.'];
        }

        $path = $directory.'/'.basename((string) $archive['file']);

        if (! is_file($path) || ! hash_equals((string) $archive['sha256'], (string) hash_file('sha256', $path))) {
            return ['name' => $name, 'ok' => false, 'detail' => 'The files archive is missing or has changed since it was taken.'];
        }

        $plain = $path;
        $temp = null;

        try {
            if (! empty($manifest['encrypted'])) {
                $temp = tempnam(sys_get_temp_dir(), 'assets-restore-files-');
                BackupCipher::decryptFile($path, $temp);
                $plain = $temp;
            }

            $zip = new \ZipArchive;

            if ($zip->open($plain) !== true) {
                return ['name' => $name, 'ok' => false, 'detail' => 'The files archive could not be opened.'];
            }

            $bad = [];

            foreach ($listed as $file) {
                $stream = $zip->getStream((string) $file['path']);

                if ($stream === false) {
                    $bad[] = $file['path'].' (missing)';

                    continue;
                }

                $context = hash_init('sha256');

                while (! feof($stream)) {
                    hash_update($context, (string) fread($stream, 1048576));
                }

                fclose($stream);

                if (! hash_equals((string) ($file['sha256'] ?? ''), hash_final($context))) {
                    $bad[] = $file['path'].' (changed)';
                }
            }

            $zip->close();

            return ['name' => $name, 'ok' => $bad === [], 'detail' => $bad === [] ? count($listed).' files, each with the hash it had.' : 'Not as taken: '.implode('; ', array_slice($bad, 0, 5))];
        } catch (\Throwable $e) {
            return ['name' => $name, 'ok' => false, 'detail' => 'The files archive could not be read ('.$e->getMessage().').'];
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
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
