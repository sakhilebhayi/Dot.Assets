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

/**
 * Applies an approved import: every row or none, in one transaction. The step from "approved" to "applying" is one atomic update, so a second delivery of this
 * job (a retry, a double dispatch) finds nothing to claim and returns. It never retries itself: a failed import is reported, not repeated.
 */
class ApplyImportBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** One transaction for the whole file can take a while on a large register. */
    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $batchId, public readonly int $organisationId) {}

    public function handle(ImportRunner $runner): void
    {
        CurrentOrganisation::run($this->organisationId, function () use ($runner): void {
            $batch = ImportBatch::query()->find($this->batchId);

            if ($batch !== null) {
                $runner->apply($batch);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        CurrentOrganisation::run($this->organisationId, function (): void {
            $batch = ImportBatch::query()->find($this->batchId);

            // The transaction was not committed (the worker was stopped mid-way), so nothing was written.
            if ($batch !== null && $batch->status === ImportStatus::Applying) {
                $batch->forceFill(['status' => ImportStatus::Failed, 'phase' => null, 'message' => 'The import was stopped before it finished. Nothing was imported. Check the file again.', 'batch_key' => null])->save();
            }
        });
    }
}
