<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Models\ImportBatch;
use App\Services\Import\ImportRunner;
use App\Support\CurrentOrganisation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Checks an import file and writes its report. Runs once (a re-delivery finds the batch already claimed and does nothing). */
class ValidateImportBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** A 100,000-row file is read in well under a minute; the limit is for a slow disk. */
    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $batchId, public readonly int $organisationId) {}

    public function handle(ImportRunner $runner): void
    {
        CurrentOrganisation::run($this->organisationId, function () use ($runner): void {
            $batch = ImportBatch::query()->find($this->batchId);

            if ($batch !== null) {
                $runner->validate($batch);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        CurrentOrganisation::run($this->organisationId, function (): void {
            $batch = ImportBatch::query()->find($this->batchId);

            if ($batch !== null && $batch->status === ImportStatus::Validating) {
                $batch->forceFill(['status' => ImportStatus::Failed, 'phase' => null, 'message' => 'The check was stopped before it finished. Nothing was changed. Try again.', 'batch_key' => null])->save();
            }
        });
    }
}
