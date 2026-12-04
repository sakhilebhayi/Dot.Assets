<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Audit\AuditLog;
use App\Services\Operations\StorageUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Finds files on the private disk that no record owns (a failed upload, an old deployment) and, with --apply, deletes the ones that are more than a day old. The default is a
 * dry run that only lists. Every applied run is an audit entry with the count and the bytes.
 */
class StorageClean extends Command
{
    protected $signature = 'assets:storage-clean {--apply : Delete the orphans (the default only lists them)} {--organisation= : Only this organisation id}';

    protected $description = 'List (or with --apply, delete) private files that no record owns.';

    public function handle(StorageUsage $storage, AuditLog $audit): int
    {
        $organisations = $this->option('organisation') ? [(int) $this->option('organisation')] : $this->allOrganisations();
        $apply = (bool) $this->option('apply');
        $files = 0;
        $bytes = 0;

        $apply ? $this->warn('Applying: orphan files more than a day old will be DELETED.') : $this->line('Dry run: nothing will be deleted. Add --apply to delete what is listed.');

        foreach ($organisations as $organisation) {
            // The totals of THIS organisation, so its audit entry says what was done to its files and not a running total of everybody before it (round 4).
            $orgFiles = 0;
            $orgBytes = 0;

            foreach ($storage->orphans($organisation) as $path => $size) {
                // Only inside this organisation's own folder under a folder the application keeps files in: nothing else is ever deleted by this command.
                if (! $this->isOwnFolder($path, $organisation)) {
                    continue;
                }

                // A file younger than a day may belong to an upload that is still being recorded.
                if (Storage::disk(StorageUsage::DISK)->lastModified($path) > now()->subDay()->getTimestamp()) {
                    continue;
                }

                $this->line(($apply ? 'Deleted ' : 'Would delete ').$path.' ('.$size.' bytes)');
                $files++;
                $bytes += $size;
                $orgFiles++;
                $orgBytes += $size;

                if ($apply) {
                    Storage::disk(StorageUsage::DISK)->delete($path);
                }
            }

            if ($apply && $orgFiles > 0) {
                $audit->record('storage.orphans_deleted', ['organisation_id' => $organisation, 'actor' => null, 'subject_type' => 'storage', 'after' => ['files' => $orgFiles, 'bytes' => $orgBytes], 'source' => 'console']);
            }
        }

        $this->info(($apply ? 'Deleted ' : 'Found ')."{$files} orphan file(s), {$bytes} bytes.".($apply ? '' : ' Nothing was deleted: run again with --apply.'));

        return self::SUCCESS;
    }

    private function isOwnFolder(string $path, int $organisation): bool
    {
        foreach (StorageUsage::FOLDERS as $folder) {
            $root = $folder === 'imports' ? trim((string) config('assets.import.directory'), '/') : $folder;

            if (str_starts_with($path, $root.'/'.$organisation.'/') && ! str_contains($path, '..')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function allOrganisations(): array
    {
        return array_values(array_unique(array_merge($this->organisationsOnDisk(), $this->fromRecords())));
    }

    /** @return list<int> */
    private function organisationsOnDisk(): array
    {
        $ids = [];

        foreach (StorageUsage::FOLDERS as $folder) {
            $root = $folder === 'imports' ? trim((string) config('assets.import.directory'), '/') : $folder;

            foreach (Storage::disk(StorageUsage::DISK)->directories($root) as $dir) {
                if (ctype_digit(basename($dir))) {
                    $ids[] = (int) basename($dir);
                }
            }
        }

        return $ids;
    }

    /** @return list<int> */
    private function fromRecords(): array
    {
        return app(StorageUsage::class)->organisationsWithFiles();
    }
}
