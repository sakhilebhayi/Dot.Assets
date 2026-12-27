<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\ImportKind;
use App\Enums\Permission;
use App\Models\ImportBatch;
use App\Models\ImportMappingTemplate;
use App\Models\ImportSource;
use App\Models\ImportSourceRun;
use App\Models\User;
use App\Notifications\SupportNotice;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Automation\AutomationCatalogue;
use App\Services\Import\ImportRunner;
use App\Services\Integrations\Sources\HttpsSource;
use App\Services\Integrations\Sources\SftpSource;
use App\Support\CurrentOrganisation;
use App\Support\OperatorAlert;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs the scheduled import sources (spec sections 30 and 12). A source that is due fetches ONE file, and the file is handed to the same ImportRunner as an upload,
 * as the person who set the source up. That is as far as it goes: the batch is mapped with the saved mapping, checked and left "checked, waiting". Submitting it, and a
 * second person approving it, are still done by people on the Imports page, so a scheduled file can never change the register by itself. A file identical to the last
 * one fetched is "nothing new". Five failures in a row switch the source off and raise an operator alert.
 */
class ScheduledImports
{
    public function __construct(
        private readonly SftpSource $sftp,
        private readonly HttpsSource $https,
        private readonly ImportRunner $imports,
        private readonly AccessResolver $access,
        private readonly AuditLog $audit,
    ) {}

    /** Every active source that is due, for every organisation; returns how many ran. */
    public function runDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $ran = 0;

        foreach (DB::table('import_sources')->where('active', true)->distinct()->pluck('organisation_id') as $organisation) {
            CurrentOrganisation::run((int) $organisation, function () use ($now, &$ran): void {
                foreach (ImportSource::query()->where('active', true)->orderBy('id')->get() as $source) {
                    if ($this->isDue($source, $now)) {
                        $this->run($source);
                        $ran++;
                    }
                }
            });
        }

        return $ran;
    }

    public function isDue(ImportSource $source, CarbonImmutable $now): bool
    {
        if ($source->last_run_at === null) {
            return true;
        }

        $every = ['daily' => AutomationCatalogue::DAILY, 'weekly' => AutomationCatalogue::WEEKLY, 'monthly' => AutomationCatalogue::MONTHLY][$source->frequency] ?? AutomationCatalogue::DAILY;

        return AutomationCatalogue::period($every, CarbonImmutable::instance($source->last_run_at)) !== AutomationCatalogue::period($every, $now);
    }

    /** Fetch now (for the schedule, and for "run now" on the screen). The organisation must be in place. */
    public function run(ImportSource $source): ImportSourceRun
    {
        $actor = User::query()->find($source->created_by);
        $file = null;

        try {
            if ($actor === null || ! $this->access->canAcrossOrganisation($actor, Permission::ImportsUpload)) {
                $this->switchOff($source, 'The person who set this source up may no longer upload imports, so it was switched off.');

                return $this->record($source, 'failed', 'The person who set this source up may no longer upload imports.');
            }

            $file = $source->driver === 'sftp' ? $this->sftp->fetch($source) : $this->https->fetch($source);
            $hash = (string) hash_file('sha256', $file->path);

            if ($hash === $source->last_hash) {
                $this->settle($source, 'nothing_new', 'The file has not changed since the last fetch.', $hash);

                return $this->record($source, 'nothing_new', 'The file has not changed since the last fetch.', null, $file->bytes);
            }

            $kind = ImportKind::from($source->kind);
            $batch = $this->imports->upload($actor, new UploadedFile($file->path, $file->name, null, null, true), $kind);
            $message = $this->prepare($source, $actor, $batch);

            $this->settle($source, 'fetched', $message, $hash);
            $this->audit->record('source.fetched', ['subject_type' => 'import_source', 'subject_id' => (int) $source->getKey(), 'actor' => null, 'source' => 'console', 'after' => ['batch_id' => $batch->getKey(), 'bytes' => $file->bytes]]);
            $run = $this->record($source, 'fetched', $message, (int) $batch->getKey(), $file->bytes);

            $actor->notify(new SupportNotice('integration.import_ready', 'A scheduled import is ready', $source->name.': '.$message, route('imports.show', $batch)));

            return $run;
        } catch (SourceFailed|ValidationException $e) {
            return $this->failed($source, $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->failed($source, 'The fetch stopped unexpectedly ('.class_basename($e).').');
        } finally {
            if ($file !== null) {
                @unlink($file->path);
            }
        }
    }

    /** Map the batch with the saved mapping and queue the check; without one it waits to be mapped by a person. */
    private function prepare(ImportSource $source, User $actor, ImportBatch $batch): string
    {
        $template = $source->template_id === null ? null : ImportMappingTemplate::query()->find($source->template_id);

        if ($template === null) {
            return 'Fetched. It needs its columns chosen on the Imports page.';
        }

        try {
            $batch = $this->imports->saveMapping($actor, $batch, $template->mapping, $batch->options ?? []);
            $this->imports->queueValidation($batch);
        } catch (ValidationException $e) {
            return 'Fetched, but the columns no longer match the saved mapping: '.(string) collect($e->errors())->flatten()->first();
        }

        return 'Fetched and being checked. A person still has to submit it and a second person approve it.';
    }

    private function failed(ImportSource $source, string $message): ImportSourceRun
    {
        $source->refresh();
        $failures = $source->failures + 1;
        $source->forceFill(['failures' => $failures, 'last_status' => 'failed', 'last_message' => mb_substr($message, 0, 300), 'last_run_at' => now()])->save();

        if ($source->active && $failures >= (int) config('assets.sources.disable_after')) {
            $this->switchOff($source, 'Switched off after '.$failures.' failed fetches in a row.');
        }

        return $this->record($source, 'failed', $message);
    }

    private function switchOff(ImportSource $source, string $reason): void
    {
        $source->forceFill(['active' => false, 'last_message' => mb_substr($reason, 0, 300)])->save();
        $this->audit->record('source.switched_off', ['subject_type' => 'import_source', 'subject_id' => (int) $source->getKey(), 'actor' => null, 'source' => 'console', 'reason' => $reason]);
        OperatorAlert::raise('A scheduled import source was switched off', 'The import source "'.$source->name.'" (organisation '.$source->organisation_id.'): '.$reason);
    }

    private function settle(ImportSource $source, string $status, string $message, string $hash): void
    {
        $source->forceFill(['failures' => 0, 'last_status' => $status, 'last_message' => mb_substr($message, 0, 300), 'last_hash' => $hash, 'last_run_at' => now()])->save();
    }

    private function record(ImportSource $source, string $status, string $message, ?int $batchId = null, int $bytes = 0): ImportSourceRun
    {
        return ImportSourceRun::query()->create(['source_id' => $source->getKey(), 'status' => $status, 'message' => mb_substr($message, 0, 300), 'batch_id' => $batchId, 'bytes' => $bytes]);
    }
}
