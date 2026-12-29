<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\SupportStatus;
use App\Enums\VerificationStatus;
use App\Jobs\ApplyImportBatch;
use App\Jobs\ValidateImportBatch;
use App\Models\Asset;
use App\Models\ImportBatch;
use App\Models\ImportEffect;
use App\Models\ImportMappingTemplate;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Import\Kinds\Handlers;
use App\Services\Import\Kinds\KindHandler;
use App\Services\Import\Reading\FileOpener;
use App\Services\Import\Reading\ImportFileException;
use App\Services\Import\Reading\TableReader;
use App\Services\Import\Reading\XlsxReader;
use App\Services\Register\AssetChanges;
use App\Services\Register\StructureService;
use App\Support\BusinessTurn;
use App\Support\CurrentOrganisation;
use App\Support\StructureKinds;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The life of an import batch: UPLOAD, MAP, VALIDATE (a report, nothing written), SUBMIT, APPROVE by a second person, APPLY (all rows or none, in one transaction)
 * and, if nothing has touched the result since, ROLL BACK. Every step is an audit entry. The file is read as a stream and never held whole in memory.
 * A file is applied once: its fingerprint is the batch key, and the step into "applying" is claimed with one atomic update.
 */
class ImportRunner
{
    public function __construct(private readonly AuditLog $audit, private readonly ApprovalGuard $guard) {}

    /**
     * Take an uploaded file: check what it really is, read its header, keep it on the private disk and start a batch. The same file for the same kind is the
     * same batch (a double click or a retry returns the one already there; check wasRecentlyCreated).
     *
     * @throws ValidationException
     */
    public function upload(User $actor, UploadedFile $file, ImportKind $kind): ImportBatch
    {
        $max = (int) config('assets.import.max_bytes');

        if ((int) $file->getSize() > $max || ! $file->isValid()) {
            throw ValidationException::withMessages(['file' => 'The file is larger than '.round($max / 1048576).' MB, or did not arrive whole. Split it, or save it as CSV, and try again.']);
        }

        $real = (string) $file->getRealPath();
        $name = $this->cleanName($file->getClientOriginalName());

        try {
            $format = FileOpener::sniff($real, $name);
            $reader = FileOpener::open($real, $name);
            $headers = $this->headersOf($reader);
        } catch (ImportFileException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $hash = hash_file('sha256', $real);
        $key = substr(hash('sha256', $kind->value.'|'.$hash), 0, 40);

        $existing = ImportBatch::query()->where('batch_key', $key)->first();

        if ($existing !== null) {
            return $existing;
        }

        $path = trim((string) config('assets.import.directory'), '/').'/'.CurrentOrganisation::id().'/'.Str::uuid().'.'.($format === 'xlsx' ? 'xlsx' : 'csv');
        Storage::disk($this->disk())->put($path, (string) file_get_contents($real));

        try {
            return DB::transaction(function () use ($actor, $kind, $name, $path, $hash, $key, $format, $real, $headers): ImportBatch {
                $batch = ImportBatch::query()->create([
                    'kind' => $kind, 'status' => ImportStatus::Uploaded, 'original_name' => $name, 'stored_path' => $path, 'file_hash' => $hash,
                    'size_bytes' => (int) filesize($real), 'format' => $format, 'headers' => $headers, 'options' => ['mode' => 'create_or_update'], 'batch_key' => $key, 'uploaded_by' => $actor->getKey(),
                ]);

                $this->audit->record('import.uploaded', ['subject' => $batch, 'actor' => $actor, 'after' => ['kind' => $kind->value, 'file' => $name, 'bytes' => $batch->size_bytes, 'sha256' => $hash]]);

                return $batch;
            });
        } catch (UniqueConstraintViolationException) {
            Storage::disk($this->disk())->delete($path);

            return ImportBatch::query()->where('batch_key', $key)->firstOrFail();
        }
    }

    /**
     * Save the column mapping and the options of a batch, and send it back to "columns mapped" (a new mapping means a new check).
     *
     * @param  array<string, string>  $mapping  field => header
     * @param  array<string, mixed>  $options
     *
     * @throws ValidationException
     */
    public function saveMapping(User $actor, ImportBatch $batch, array $mapping, array $options, ?string $templateName = null): ImportBatch
    {
        return BusinessTurn::fresh($batch, function () use ($actor, $batch, $mapping, $options, $templateName): ImportBatch {
            if (! in_array($batch->status, [ImportStatus::Uploaded, ImportStatus::Mapped, ImportStatus::Validated], true)) {
                throw ValidationException::withMessages(['mapping' => 'This batch can no longer be changed. Upload the file again to start over.']);
            }

            $handler = Handlers::for($batch->kind);
            $mapping = array_filter($mapping, fn ($header) => filled($header));
            $problems = ColumnMapper::problems($mapping, $batch->headers ?? [], $handler->fields());

            if ($problems !== []) {
                throw ValidationException::withMessages(['mapping' => $problems]);
            }

            $clean = $this->cleanOptions($batch->kind, $options);

            $batch->forceFill(['mapping' => $mapping, 'options' => $clean, 'status' => ImportStatus::Mapped, 'message' => null])->save();
            $this->resetResults($batch);

            if (filled($templateName)) {
                ImportMappingTemplate::query()->updateOrCreate(
                    ['kind' => $batch->kind, 'name' => mb_substr((string) $templateName, 0, 120)],
                    ['mapping' => $mapping, 'created_by' => $actor->getKey()],
                );
            }

            $this->audit->record('import.mapped', ['subject' => $batch, 'actor' => $actor, 'after' => ['columns' => count($mapping), 'options' => $clean]]);

            return $batch->refresh();
        });
    }

    /** Choose another sheet of an .xlsx upload: the header is read again and the mapping starts over. */
    public function chooseSheet(ImportBatch $batch, string $sheet): ImportBatch
    {
        return BusinessTurn::fresh($batch, function () use ($batch, $sheet): ImportBatch {
            if ($batch->format !== 'xlsx' || ! in_array($batch->status, [ImportStatus::Uploaded, ImportStatus::Mapped, ImportStatus::Validated], true)) {
                return $batch;
            }

            try {
                $reader = FileOpener::open($this->absolute($batch), $batch->original_name, $sheet);
                $headers = $this->headersOf($reader);
            } catch (ImportFileException $e) {
                throw ValidationException::withMessages(['sheet' => $e->getMessage()]);
            }

            $batch->forceFill(['sheet' => $sheet, 'headers' => $headers, 'mapping' => null, 'status' => ImportStatus::Uploaded])->save();
            $this->resetResults($batch);

            return $batch->refresh();
        });
    }

    /** @return list<string> the visible sheets of an .xlsx batch, empty for CSV */
    public function sheets(ImportBatch $batch): array
    {
        if ($batch->format !== 'xlsx') {
            return [];
        }

        try {
            $reader = FileOpener::open($this->absolute($batch), $batch->original_name, $batch->sheet);

            return $reader instanceof XlsxReader ? $reader->sheetNames() : [];
        } catch (ImportFileException) {
            return [];
        }
    }

    /** Queue the check. The page polls progress() until the status is no longer "checking". */
    public function queueValidation(ImportBatch $batch): void
    {
        if (! in_array($batch->status, [ImportStatus::Mapped, ImportStatus::Validated], true) || blank($batch->mapping)) {
            throw ValidationException::withMessages(['validate' => 'Choose the columns first.']);
        }

        ValidateImportBatch::dispatch($batch->getKey(), (int) $batch->organisation_id);
    }

    /** The job body of the check: reads every row, writes the report, changes nothing in the register. */
    public function validate(ImportBatch $batch): void
    {
        $claimed = ImportBatch::query()->whereKey($batch->getKey())->whereIn('status', [ImportStatus::Mapped->value, ImportStatus::Validated->value])
            ->update(['status' => ImportStatus::Validating->value, 'phase' => 'Reading the file', 'message' => null, 'progress_done' => 0]);

        if ($claimed !== 1) {
            return;
        }

        $batch->refresh();
        $this->resetResults($batch);

        try {
            $tally = $this->scan($batch, null, null);

            $batch->forceFill([
                'status' => ImportStatus::Validated, 'phase' => null, 'validated_at' => now(), 'total_rows' => $tally['total'], 'valid_rows' => $tally['valid'],
                'error_rows' => $tally['error_rows'], 'warning_rows' => $tally['warning_rows'], 'duplicate_rows' => $tally['duplicates'], 'create_count' => $tally['create'],
                'update_count' => $tally['update'], 'unchanged_count' => $tally['unchanged'], 'issue_count' => $tally['issues'], 'progress_done' => $tally['total'], 'progress_total' => $tally['total'],
            ])->save();

            $this->audit->record('import.validated', ['subject' => $batch, 'actor' => $batch->uploaded_by, 'after' => ['rows' => $tally['total'], 'errors' => $tally['error_rows'], 'warnings' => $tally['warning_rows'], 'create' => $tally['create'], 'update' => $tally['update']]]);
        } catch (ImportFileException|ImportFailure $e) {
            $this->fail($batch, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->fail($batch, 'The check stopped unexpectedly. Nothing was changed. Try again; if it keeps happening, tell your administrator.');
        }
    }

    /** @throws ValidationException */
    public function submit(User $actor, ImportBatch $batch): ImportBatch
    {
        return BusinessTurn::fresh($batch, function () use ($actor, $batch): ImportBatch {
            if ($batch->status !== ImportStatus::Validated) {
                throw ValidationException::withMessages(['submit' => 'Check the file first.']);
            }

            if ($batch->error_rows > 0) {
                throw ValidationException::withMessages(['submit' => 'The file has rows with errors. Correct them and upload the file again: an import is all rows or none.']);
            }

            if ($batch->create_count + $batch->update_count === 0 && ! $batch->kind->isSnapshot()) {
                throw ValidationException::withMessages(['submit' => 'Nothing in this file would change the register.']);
            }

            if ($batch->total_rows === 0) {
                throw ValidationException::withMessages(['submit' => 'The file has no rows.']);
            }

            $batch->forceFill(['status' => ImportStatus::AwaitingApproval])->save();
            $this->audit->record('import.submitted', ['subject' => $batch, 'actor' => $actor, 'approval_status' => 'pending', 'after' => ['create' => $batch->create_count, 'update' => $batch->update_count]]);

            return $batch->refresh();
        });
    }

    /**
     * A second person approves (and the import starts) or rejects. The person who uploaded can never decide their own batch.
     *
     * @throws ApprovalRefused
     * @throws ValidationException
     */
    public function decide(User $decider, ImportBatch $batch, bool $approve, ?string $note = null): ImportBatch
    {
        BusinessTurn::fresh($batch, function () use ($decider, $batch, $approve, $note): void {
            if ($batch->status !== ImportStatus::AwaitingApproval) {
                throw new ApprovalRefused('This import has already been decided, or is not waiting for approval.');
            }

            $this->guard->assertDifferentPeople($batch->uploaded_by, $decider->getKey(), 'import');

            if (! $approve && blank($note)) {
                throw ValidationException::withMessages(['note' => 'Say why the import is rejected.']);
            }

            $batch->forceFill([
                'status' => $approve ? ImportStatus::Approved : ImportStatus::Rejected, 'decided_by' => $decider->getKey(), 'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'batch_key' => $approve ? $batch->batch_key : null,
            ])->save();

            $this->audit->record($approve ? 'import.approved' : 'import.rejected', ['subject' => $batch, 'actor' => $decider, 'reason' => $note, 'approval_status' => $approve ? 'approved' : 'rejected']);

            if ($approve) {
                ApplyImportBatch::dispatch($batch->getKey(), (int) $batch->organisation_id)->afterCommit();
            } else {
                DB::afterCommit(fn () => $this->deleteFile($batch));
            }
        });

        return $batch->refresh();
    }

    /** The job body of the import itself. Everything or nothing: one transaction, claimed once. */
    public function apply(ImportBatch $batch): void
    {
        $claimed = ImportBatch::query()->whereKey($batch->getKey())->where('status', ImportStatus::Approved->value)
            ->update(['status' => ImportStatus::Applying->value, 'phase' => 'Importing', 'progress_done' => 0, 'message' => null]);

        if ($claimed !== 1) {
            return;
        }

        $batch->refresh();
        $uploader = User::query()->findOrFail($batch->uploaded_by);
        $approver = User::query()->findOrFail($batch->decided_by);

        try {
            DB::transaction(function () use ($batch, $uploader, $approver): void {
                $handler = Handlers::for($batch->kind);
                $tally = $this->scan($batch, $uploader, $approver, $handler);
                $handler->finish($batch, $uploader);

                $last = (int) DB::table('asset_changes')->where('organisation_id', $batch->organisation_id)->max('id');
                ImportEffect::query()->where('batch_id', $batch->getKey())->update(['last_change_id' => $last]);

                $batch->forceFill([
                    'status' => ImportStatus::Applied, 'phase' => null, 'applied_at' => now(), 'total_rows' => $tally['total'], 'valid_rows' => $tally['valid'],
                    'create_count' => $tally['create'], 'update_count' => $tally['update'], 'unchanged_count' => $tally['unchanged'], 'progress_done' => $tally['total'], 'progress_total' => $tally['total'],
                ])->save();

                $this->audit->record('import.applied', ['subject' => $batch, 'actor' => $uploader, 'approval_status' => 'approved', 'reason' => 'Approved by '.$approver->name, 'after' => ['rows' => $tally['total'], 'created' => $tally['create'], 'updated' => $tally['update'], 'unchanged' => $tally['unchanged']]]);
            });
        } catch (ImportFailure|ImportFileException $e) {
            $this->failAfterRollback($batch, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->failAfterRollback($batch, 'The import stopped unexpectedly. Nothing was imported. Try again; if it keeps happening, tell your administrator.');
        }
    }

    /**
     * Undo an applied batch, but only if nothing has touched its results since. Everything it created is removed, everything it updated goes back to what it was,
     * through the same writers and with the same trail; or nothing at all changes and the reasons are listed.
     *
     * @throws ValidationException
     */
    public function rollback(User $actor, ImportBatch $batch, string $reason): ImportBatch
    {
        return BusinessTurn::fresh($batch, function () use ($actor, $batch, $reason): ImportBatch {
            if ($batch->status !== ImportStatus::Applied) {
                throw ValidationException::withMessages(['rollback' => 'Only an import that was applied can be rolled back.']);
            }

            if (blank($reason)) {
                throw ValidationException::withMessages(['reason' => 'Say why the import is rolled back.']);
            }

            $blockers = $this->rollbackBlockers($batch);

            if ($blockers !== []) {
                throw ValidationException::withMessages(['rollback' => array_merge(['It cannot be rolled back: what it did has changed since.'], $blockers)]);
            }

            try {
                DB::transaction(function () use ($actor, $batch, $reason): void {
                    $this->undo($actor, $batch, $reason);

                    $batch->forceFill(['status' => ImportStatus::RolledBack, 'rolled_back_by' => $actor->getKey(), 'rolled_back_at' => now(), 'batch_key' => null])->save();
                    $this->audit->record('import.rolled_back', ['subject' => $batch, 'actor' => $actor, 'reason' => $reason]);
                });
            } catch (QueryException) {
                throw ValidationException::withMessages(['rollback' => 'It cannot be rolled back: something it created is now used by something else. Nothing was changed.']);
            }

            return $batch->refresh();
        });
    }

    /** @throws ValidationException */
    public function cancel(User $actor, ImportBatch $batch): ImportBatch
    {
        return BusinessTurn::fresh($batch, function () use ($actor, $batch): ImportBatch {
            if (! in_array($batch->status, [ImportStatus::Uploaded, ImportStatus::Mapped, ImportStatus::Validated, ImportStatus::AwaitingApproval, ImportStatus::Failed], true)) {
                throw ValidationException::withMessages(['cancel' => 'This import can no longer be cancelled.']);
            }

            $batch->forceFill(['status' => ImportStatus::Cancelled, 'batch_key' => null])->save();
            $this->audit->record('import.cancelled', ['subject' => $batch, 'actor' => $actor]);

            DB::afterCommit(fn () => $this->deleteFile($batch));

            return $batch->refresh();
        });
    }

    /** @return array{status: string, label: string, busy: bool, phase: string|null, done: int, total: int, message: string|null} */
    public function progress(ImportBatch $batch): array
    {
        $live = $batch->status->isBusy() ? Cache::store('file')->get($this->progressKey($batch)) : null;

        return [
            'status' => $batch->status->value, 'label' => $batch->status->label(), 'busy' => $batch->status->isBusy(), 'phase' => $batch->phase,
            'done' => (int) ($live['done'] ?? $batch->progress_done), 'total' => (int) $batch->progress_total, 'message' => $batch->message,
        ];
    }

    /** The absolute path of the stored file. */
    public function absolute(ImportBatch $batch): string
    {
        return Storage::disk($this->disk())->path($batch->stored_path);
    }

    /**
     * The one pass over the file, used by the check (read-only) and by the import (writing). Returns the tally.
     *
     * @return array{total: int, valid: int, error_rows: int, warning_rows: int, duplicates: int, create: int, update: int, unchanged: int, issues: int}
     */
    private function scan(ImportBatch $batch, ?User $actor, ?User $approver, ?KindHandler $handler = null): array
    {
        $writing = $actor !== null && $approver !== null;
        $handler ??= Handlers::for($batch->kind);
        $fields = $handler->fields();
        $handler->begin($batch);

        $reader = FileOpener::open($this->absolute($batch), $batch->original_name, $batch->sheet);
        $headers = $reader->headers();
        $positions = [];

        foreach (($batch->mapping ?? []) as $field => $header) {
            $at = array_search($header, $headers, true);

            if ($at === false) {
                throw new ImportFailure('The column "'.$header.'" is not in the file any more.');
            }

            $positions[$field] = (int) $at;
        }

        $maxRows = (int) config('assets.import.max_rows');
        $storeMax = (int) config('assets.import.issues_stored_max');
        $chunk = (int) config('assets.import.chunk');
        $tally = ['total' => 0, 'valid' => 0, 'error_rows' => 0, 'warning_rows' => 0, 'duplicates' => 0, 'create' => 0, 'update' => 0, 'unchanged' => 0, 'issues' => 0];
        $issues = [];
        $effects = [];
        $stored = 0;

        foreach ($reader->rows() as $number => $row) {
            if (++$tally['total'] > $maxRows) {
                throw new ImportFileException('The file has more than '.number_format($maxRows).' rows. Split it into smaller files.');
            }

            $cells = [];

            foreach ($positions as $field => $index) {
                $cells[$field] = (string) ($row[$index] ?? '');
            }

            $outcome = $handler->check($number, $cells);

            if ($outcome->failed()) {
                $tally['error_rows']++;

                if ($writing) {
                    $first = $outcome->errors[0];

                    throw new ImportFailure('Row '.$number.' no longer passes the check: '.$this->sentence($fields, $first).' The register changed since the file was checked. Nothing was imported; check the file again.');
                }
            } else {
                $tally['valid']++;
                $tally[match ($outcome->action) {
                    RowOutcome::CREATE => 'create', RowOutcome::UPDATE => 'update', default => 'unchanged',
                }]++;
            }

            if ($outcome->warnings !== []) {
                $tally['warning_rows']++;
            }

            if ($outcome->duplicate) {
                $tally['duplicates']++;
            }

            if (! $writing) {
                foreach ([['error', $outcome->errors], ['warning', $outcome->warnings]] as [$severity, $list]) {
                    foreach ($list as $issue) {
                        $tally['issues']++;

                        if ($stored < $storeMax) {
                            $issues[] = ['batch_id' => $batch->getKey(), 'row_number' => $number, 'severity' => $severity, 'code' => $issue['code'], 'field' => $issue['field'],
                                'message' => mb_substr($this->sentence($fields, $issue), 0, 300), 'value' => $issue['value'] !== null ? mb_substr($issue['value'], 0, 120) : null];
                            $stored++;
                        }
                    }
                }
            } elseif (in_array($outcome->action, [RowOutcome::CREATE, RowOutcome::UPDATE], true)) {
                $effect = $handler->apply($outcome, $batch, $actor, $approver);

                if ($effect !== null) {
                    $effects[] = ['batch_id' => $batch->getKey(), 'subject_type' => $effect['subject_type'], 'subject_id' => $effect['subject_id'], 'action' => $effect['action'],
                        'before' => $effect['before'] === null ? null : json_encode($effect['before']), 'after' => $effect['after'] === null ? null : json_encode($effect['after'])];
                }
            }

            if ($tally['total'] % $chunk === 0) {
                $this->flush($issues, $effects);
                $this->tick($batch, $tally['total']);
            }
        }

        if (! $writing) {
            foreach ($reader->notes() as $note) {
                $issues[] = ['batch_id' => $batch->getKey(), 'row_number' => 0, 'severity' => 'warning', 'code' => 'note', 'field' => null, 'message' => mb_substr($note, 0, 300), 'value' => null];
                $tally['issues']++;
            }
        }

        $this->flush($issues, $effects);
        $this->tick($batch, $tally['total']);

        return $tally;
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @param  list<array<string, mixed>>  $effects
     */
    private function flush(array &$issues, array &$effects): void
    {
        if ($issues !== []) {
            DB::table('import_issues')->insert($issues);
            $issues = [];
        }

        if ($effects !== []) {
            DB::table('import_effects')->insert($effects);
            $effects = [];
        }
    }

    private function tick(ImportBatch $batch, int $done): void
    {
        Cache::store('file')->put($this->progressKey($batch), ['done' => $done], 3600);
    }

    private function progressKey(ImportBatch $batch): string
    {
        return 'import-progress:'.$batch->getKey();
    }

    /**
     * @param  array<string, array{label: string, required: bool, hint: string, aliases: list<string>}>  $fields
     * @param  array{code: string, field: ?string, message: string, value: ?string}  $issue
     */
    private function sentence(array $fields, array $issue): string
    {
        $message = $issue['message'];

        if ($message === '' || ! ctype_lower($message[0])) {
            return $message;
        }

        $label = $issue['field'] !== null ? ($fields[$issue['field']]['label'] ?? $issue['field']) : 'The value';

        return $label.' '.$message;
    }

    /** @return list<string> */
    private function headersOf(TableReader $reader): array
    {
        $headers = $reader->headers();
        $named = array_filter($headers, fn ($h) => $h !== '');

        if ($named === []) {
            throw new ImportFileException('The header row has no column names.');
        }

        $counts = array_count_values($named);

        foreach ($counts as $header => $n) {
            if ($n > 1) {
                throw new ImportFileException('Two columns are both called "'.$header.'". Give each column its own name and upload the file again.');
            }
        }

        return $headers;
    }

    /** @param  array<string, mixed>  $options */
    private function cleanOptions(ImportKind $kind, array $options): array
    {
        $clean = ['mode' => 'create_or_update'];

        if ($kind->updatesExisting() && ($options['mode'] ?? null) === 'create_only') {
            $clean['mode'] = 'create_only';
        }

        if ($kind === ImportKind::AssetRegister) {
            $allowed = array_map(fn ($s) => $s->value, AssetChanges::ENTRY_STATES);
            $clean['lifecycle'] = in_array($options['lifecycle'] ?? null, $allowed, true) ? $options['lifecycle'] : 'in_service';
        }

        if ($kind->needsAsAt()) {
            try {
                $asAt = Normaliser::date((string) ($options['as_at'] ?? ''));
            } catch (ValueRejected) {
                throw ValidationException::withMessages(['as_at' => 'Say the date this financial register is as at, for example 2025-03-31.']);
            }

            if ($asAt > now()->format('Y-m-d')) {
                throw ValidationException::withMessages(['as_at' => 'The financial register cannot be as at a date in the future.']);
            }

            $clean['as_at'] = $asAt;

            if ($kind->isLedger() && trim((string) ($options['period_start'] ?? '')) !== '') {
                try {
                    $clean['period_start'] = Normaliser::date((string) $options['period_start']);
                } catch (ValueRejected) {
                    throw ValidationException::withMessages(['period_start' => 'Say the date the period starts, for example 2024-04-01.']);
                }

                if ($clean['period_start'] > $asAt) {
                    throw ValidationException::withMessages(['period_start' => 'The period cannot start after it ends.']);
                }
            }
        }

        return $clean;
    }

    private function resetResults(ImportBatch $batch): void
    {
        $batch->issues()->delete();
        $batch->forceFill([
            'total_rows' => 0, 'valid_rows' => 0, 'error_rows' => 0, 'warning_rows' => 0, 'duplicate_rows' => 0, 'create_count' => 0, 'update_count' => 0,
            'unchanged_count' => 0, 'issue_count' => 0, 'progress_done' => 0, 'progress_total' => 0, 'validated_at' => null,
        ])->save();
    }

    private function fail(ImportBatch $batch, string $message): void
    {
        $batch->forceFill(['status' => ImportStatus::Failed, 'phase' => null, 'message' => mb_substr($message, 0, 500), 'batch_key' => null])->save();
        $this->audit->record('import.failed', ['subject' => $batch, 'actor' => $batch->uploaded_by, 'reason' => $message]);
    }

    /** The import's transaction has rolled back; record the failure in a new one. */
    private function failAfterRollback(ImportBatch $batch, string $message): void
    {
        $fresh = ImportBatch::query()->whereKey($batch->getKey())->firstOrFail();
        $this->fail($fresh, $message);
    }

    private function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name);

        return mb_substr(trim(basename(str_replace('\\', '/', $name))), 0, 190) ?: 'upload';
    }

    private function deleteFile(ImportBatch $batch): void
    {
        Storage::disk($this->disk())->delete($batch->stored_path);
    }

    private function disk(): string
    {
        return (string) config('assets.import.disk', 'local');
    }

    /** @return list<string> why the batch cannot be rolled back (at most twenty lines) */
    private function rollbackBlockers(ImportBatch $batch): array
    {
        $blockers = [];

        // A snapshot a reconciliation run was made from is part of that run's record: it cannot be taken away underneath it.
        if ($batch->kind->isSnapshot() && DB::table('reconciliation_runs')->where('organisation_id', $batch->organisation_id)->where(fn ($q) => $q->where('financial_batch_id', $batch->getKey())->orWhere('ledger_batch_id', $batch->getKey())->orWhere('statement_batch_id', $batch->getKey()))->exists()) {
            $blockers[] = 'A reconciliation run was made from it, so it has to stay.';
        }

        foreach ($batch->effects()->orderBy('id')->lazyById(500) as $effect) {
            if (count($blockers) >= 20) {
                break;
            }

            if ($effect->subject_type === 'asset') {
                $number = Asset::query()->whereKey($effect->subject_id)->value('asset_number');

                if ($number === null) {
                    $blockers[] = 'Asset '.$effect->subject_id.' no longer exists.';

                    continue;
                }

                // Work that has started on the asset since it was imported must not be pulled out from under the people doing it (round 4).
                foreach ($this->openWorkOn((int) $effect->subject_id) as $why) {
                    $blockers[] = "Asset {$number} {$why}.";
                }

                $later = DB::table('asset_changes')->where('asset_id', $effect->subject_id)->where('id', '>', (int) $effect->last_change_id)->exists();

                if ($later) {
                    $blockers[] = "Asset {$number} has been changed since the import.";
                } elseif ($effect->action === 'created' && DB::table('approval_requests')->where('asset_id', $effect->subject_id)->exists()) {
                    $blockers[] = "Asset {$number} has approval requests.";
                }

                continue;
            }

            if ($effect->subject_type === 'financial_lines') {
                continue;
            }

            $class = StructureKinds::find($effect->subject_type)['model'] ?? null;
            $row = $class !== null ? $class::query()->whereKey($effect->subject_id)->first() : null;

            if ($row === null) {
                $blockers[] = ucfirst($effect->subject_type).' '.$effect->subject_id.' no longer exists.';

                continue;
            }

            foreach (($effect->after ?? []) as $field => $value) {
                if ((string) $row->getAttribute($field) !== (string) $value && $field !== 'parent_code') {
                    $blockers[] = ucfirst(rtrim($effect->subject_type, 's')).' '.($row->getAttribute('code') ?? $row->getAttribute('name')).' has been changed since the import.';

                    break;
                }
            }
        }

        return $blockers;
    }

    /** @return list<string> what is still open on the asset: a movement, a verification project, a work order or a support call */
    private function openWorkOn(int $assetId): array
    {
        $open = [];

        if (DB::table('movement_items')->where('asset_id', $assetId)->whereNotNull('open_asset_id')->exists()) {
            $open[] = 'is in a movement that has not finished';
        }

        if (DB::table('verification_records')->join('verification_projects', 'verification_projects.id', '=', 'verification_records.project_id')->where('verification_records.asset_id', $assetId)->where('verification_projects.status', '<>', VerificationStatus::Closed->value)->exists()) {
            $open[] = 'is part of a verification project that is still running';
        }

        if (DB::table('work_orders')->where('asset_id', $assetId)->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS])->exists()) {
            $open[] = 'has an open work order';
        }

        $openStatuses = array_values(array_map(fn (SupportStatus $s) => $s->value, array_filter(SupportStatus::cases(), fn (SupportStatus $s) => $s->isOpen())));

        if (DB::table('support_call_assets')->join('support_calls', 'support_calls.id', '=', 'support_call_assets.support_call_id')->where('support_call_assets.asset_id', $assetId)->whereIn('support_calls.status', $openStatuses)->exists()) {
            $open[] = 'has an open support call';
        }

        return $open;
    }

    private function undo(User $actor, ImportBatch $batch, string $reason): void
    {
        $source = 'rollback:'.$batch->getKey();
        $changes = app(AssetChanges::class);
        $structure = app(StructureService::class);
        $why = 'Import batch '.$batch->getKey().' rolled back: '.$reason;

        foreach ($batch->effects()->orderByDesc('id')->lazyByIdDesc(500) as $effect) {
            if ($effect->subject_type === 'asset') {
                $asset = Asset::query()->whereKey($effect->subject_id)->lockForUpdate()->firstOrFail();

                if ($effect->action === 'created') {
                    // History is never deleted (asset_changes is append-only), so an asset the import created is withdrawn: archived, with its number, barcode and RFID tag released.
                    $changes->withdrawImported($actor, $asset, $source, $why, $batch->getKey());
                } else {
                    $changes->apply($asset, $effect->before ?? [], $actor, $source, $why, 'approved', null, 'asset.import_rolled_back');
                }

                continue;
            }

            if ($effect->subject_type === 'financial_lines') {
                DB::table('financial_register_lines')->where('batch_id', $batch->getKey())->delete();

                continue;
            }

            $class = StructureKinds::find($effect->subject_type)['model'];
            $row = $class::query()->whereKey($effect->subject_id)->lockForUpdate()->firstOrFail();

            if ($effect->action === 'created') {
                $this->audit->record('structure.import_removed', ['subject' => $row, 'actor' => $actor, 'before' => $effect->after, 'reason' => $why, 'source' => $source]);
                $row->delete();
            } else {
                $structure->update($actor, $row, $effect->before ?? []);
            }
        }

        // A financial register batch carries its lines, not effects.
        if ($batch->kind === ImportKind::FinancialRegister) {
            DB::table('financial_register_lines')->where('batch_id', $batch->getKey())->delete();
        }

        if ($batch->kind->isLedger()) {
            DB::table('ledger_lines')->where('batch_id', $batch->getKey())->delete();
        }
    }
}
