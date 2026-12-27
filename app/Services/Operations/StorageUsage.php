<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\RegisterDocument;
use App\Models\StorageQuota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What an organisation's private files take up (spec section 35), counted from the records that own them: the size each upload was stored with, so the page is a few
 * indexed sums, never a walk of the disk. Orphans (a file on the disk that no record owns, left by a failed upload or an old deployment) are found by comparing the
 * disk with the records, and only ever cleaned by the dry-run-first command. The quota is data per organisation; the default comes from config.
 */
class StorageUsage
{
    public const DISK = 'local';

    /** The folders that hold an organisation's files, each as `<folder>/<organisation id>/...`. */
    public const FOLDERS = ['imports', 'documents', 'verification', 'condition'];

    /** @return array<string, array{label: string, bytes: int, files: int}> */
    public function categories(int $organisationId): array
    {
        $sum = fn (string $table, ?callable $where = null) => (function () use ($table, $organisationId, $where): array {
            $q = DB::table($table)->where('organisation_id', $organisationId);

            if ($where !== null) {
                $where($q);
            }

            $row = $q->selectRaw('coalesce(sum(size_bytes), 0) as bytes, count(*) as files')->first();

            return [(int) $row->bytes, (int) $row->files];
        })();

        [$imports, $importFiles] = $sum('import_batches', fn ($q) => $q->where('stored_path', '<>', ''));
        [$verification, $verificationFiles] = $sum('verification_photos');
        [$condition, $conditionFiles] = $sum('condition_photos');
        [$support, $supportFiles] = $sum((new RegisterDocument)->getTable(), fn ($q) => $q->where('subject_type', 'support_call'));
        [$documents, $documentFiles] = $sum((new RegisterDocument)->getTable(), fn ($q) => $q->where('subject_type', '<>', 'support_call'));

        return [
            'imports' => ['label' => 'Import files', 'bytes' => $imports, 'files' => $importFiles],
            'verification' => ['label' => 'Scan photographs', 'bytes' => $verification, 'files' => $verificationFiles],
            'condition' => ['label' => 'Condition photographs', 'bytes' => $condition, 'files' => $conditionFiles],
            'support' => ['label' => 'Support call attachments', 'bytes' => $support, 'files' => $supportFiles],
            'documents' => ['label' => 'Movement, disposal and release documents', 'bytes' => $documents, 'files' => $documentFiles],
        ];
    }

    public function total(int $organisationId): int
    {
        return array_sum(array_column($this->categories($organisationId), 'bytes'));
    }

    public function quota(int $organisationId): int
    {
        return (int) (StorageQuota::query()->forOrganisation($organisationId)->value('quota_bytes') ?? config('assets.operations.default_quota_bytes'));
    }

    public function percent(int $organisationId): float
    {
        $quota = $this->quota($organisationId);

        return $quota <= 0 ? 0.0 : round(100 * $this->total($organisationId) / $quota, 1);
    }

    /** The highest warning threshold reached (80, 95), or null. */
    public function warningLevel(int $organisationId): ?int
    {
        $percent = $this->percent($organisationId);
        $reached = array_filter((array) config('assets.operations.storage_warn_percent', [80, 95]), fn ($p) => $percent >= $p);

        return $reached === [] ? null : (int) max($reached);
    }

    /**
     * Files on the disk under this organisation's folders that no record owns, as path => bytes. Bounded: at most `$limit` files are looked at.
     *
     * @return array<string, int>
     */
    public function orphans(int $organisationId, int $limit = 50000): array
    {
        $disk = Storage::disk(self::DISK);
        $known = $this->knownPaths($organisationId);
        $orphans = [];
        $seen = 0;

        foreach (self::FOLDERS as $folder) {
            foreach ($disk->allFiles($folder === 'imports' ? trim((string) config('assets.import.directory'), '/').'/'.$organisationId : "{$folder}/{$organisationId}") as $path) {
                if (++$seen > $limit) {
                    break 2;
                }

                if (! isset($known[$path])) {
                    $orphans[$path] = (int) $disk->size($path);
                }
            }
        }

        return $orphans;
    }

    /** @return array<string, true> */
    private function knownPaths(int $organisationId): array
    {
        $known = [];

        foreach ([['import_batches', 'stored_path'], ['verification_photos', 'path'], ['condition_photos', 'path'], [(new RegisterDocument)->getTable(), 'path']] as [$table, $column]) {
            foreach (DB::table($table)->where('organisation_id', $organisationId)->where($column, '<>', '')->pluck($column) as $path) {
                $known[(string) $path] = true;
            }
        }

        return $known;
    }

    /** @return list<int> the organisations that have anything stored */
    public function organisationsWithFiles(): array
    {
        $ids = [];

        foreach (['import_batches', 'verification_photos', 'condition_photos', (new RegisterDocument)->getTable()] as $table) {
            $ids = array_merge($ids, DB::table($table)->distinct()->pluck('organisation_id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Everything stored, all organisations (for the capacity snapshot). */
    public function totalAll(): int
    {
        $bytes = 0;

        foreach (['import_batches', 'verification_photos', 'condition_photos', (new RegisterDocument)->getTable()] as $table) {
            $bytes += (int) DB::table($table)->sum('size_bytes');
        }

        return $bytes;
    }
}
