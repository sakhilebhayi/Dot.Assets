<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Reconciliation\ReconciliationRuns;
use App\Support\CurrentOrganisation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Runs one reconciliation. The step from "queued" to "running" is one atomic update, so a second delivery of this job finds nothing to claim and returns.
 * It never retries itself: a failed run is reported (and can be started again), not silently repeated.
 */
class RunReconciliation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $runId, public readonly int $organisationId) {}

    public function handle(ReconciliationRuns $runs): void
    {
        CurrentOrganisation::run($this->organisationId, fn () => $runs->execute($this->runId));
    }

    public function failed(Throwable $e): void
    {
        CurrentOrganisation::run($this->organisationId, fn () => app(ReconciliationRuns::class)->markFailed($this->runId, 'The run was stopped before it finished. Start it again.'));
    }
}
