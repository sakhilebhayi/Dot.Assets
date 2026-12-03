<?php

namespace Tests\Concerns;

use App\Enums\ImportKind;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\ImportBatch;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Support\CurrentOrganisation;

/**
 * A company with a preparer (starts runs, proposes), a decider (decides, signs off) and the small structure of the import tests, a way to put assets in the
 * register and a financial register or ledger in through the REAL import flow (so the lines are exactly what an import writes), and a way to run.
 */
trait BuildsReconciliation
{
    use BuildsImports;

    protected function setUpReconciliation(): void
    {
        $this->setUpImports();
    }

    protected function tearDownReconciliation(): void
    {
        $this->tearDownImports();
    }

    /**
     * An asset in service, put straight in the register (the register's own writer is covered by the register tests).
     *
     * @param  array<string, mixed>  $o
     */
    protected function asset(string $number, array $o = []): Asset
    {
        return CurrentOrganisation::run($this->team->id, function () use ($number, $o): Asset {
            $cc = array_key_exists('cc', $o) ? $o['cc'] : 'CC1';
            unset($o['cc']);

            return Asset::query()->create($o + [
                'asset_number' => $number, 'description' => 'Asset '.$number, 'lifecycle' => 'in_service', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned',
                'acquisition_cost_cents' => 1000000, 'current_value_cents' => 800000, 'acquisition_date' => '2024-06-01', 'created_by' => $this->uploader->id, 'pending_approval' => false,
                'cost_centre_id' => $cc !== null ? CostCentre::query()->where('code', $cc)->value('id') : null,
            ]);
        });
    }

    /**
     * A financial register through the import flow. Each row: number, cost, carrying, [description, acquisition date, gl account, cost centre, disposed].
     *
     * @param  list<array<int, string|int|float|null>>  $rows
     */
    protected function financialRegister(array $rows, string $asAt = '2025-03-31'): ImportBatch
    {
        $csv = "asset_number,cost,carrying_value,description,acquisition_date,gl_account,cost_centre,disposed\n";

        foreach ($rows as $r) {
            $csv .= implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', array_pad($r, 8, '')))."\n";
        }

        return $this->imported(
            $this->csvFile($csv, 'finance.csv'), ImportKind::FinancialRegister,
            ['asset_number' => 'asset_number', 'cost' => 'cost', 'carrying_value' => 'carrying_value', 'description' => 'description', 'acquisition_date' => 'acquisition_date', 'gl_account' => 'gl_account', 'cost_centre' => 'cost_centre', 'disposed' => 'disposed'],
            ['as_at' => $asAt],
        );
    }

    /**
     * A general ledger or an annual statement through the import flow. Each row: GL account, asset class, opening, additions, disposals, depreciation, closing (rand).
     *
     * @param  list<array<int, string|int|float>>  $rows
     */
    protected function ledger(array $rows, ImportKind $kind = ImportKind::GeneralLedger, string $periodEnd = '2025-03-31', ?string $periodStart = '2024-04-01'): ImportBatch
    {
        $csv = "gl_account,asset_class,opening,additions,disposals,depreciation,closing\n";

        foreach ($rows as $r) {
            $csv .= implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $r))."\n";
        }

        return $this->imported(
            $this->csvFile($csv, 'ledger.csv'), $kind,
            ['gl_account' => 'gl_account', 'asset_class' => 'asset_class', 'opening' => 'opening', 'additions' => 'additions', 'disposals' => 'disposals', 'depreciation' => 'depreciation', 'closing' => 'closing'],
            ['as_at' => $periodEnd] + ($periodStart !== null ? ['period_start' => $periodStart] : []),
        );
    }

    /**
     * Start a run as the preparer and let it finish (the queue is sync in tests).
     *
     * @param  array<string, mixed>  $input
     */
    protected function reconcile(array $input = [], bool $again = false): ReconciliationRun
    {
        return CurrentOrganisation::run($this->team->id, function () use ($input, $again): ReconciliationRun {
            $run = app(ReconciliationRuns::class)->start($this->uploader, $input, $again);
            app(ReconciliationRuns::class)->execute((int) $run->getKey());

            return $run->refresh();
        });
    }

    /** @return array<string, int> count of cases by class in a run */
    protected function classes(ReconciliationRun $run): array
    {
        return CurrentOrganisation::run($this->team->id, fn () => ReconciliationException::query()->where('run_id', $run->getKey())->selectRaw('class, count(*) as c')->groupBy('class')->pluck('c', 'class')->map(fn ($c) => (int) $c)->all());
    }

    /** The one case of a class in a run (the test says which asset by number). */
    protected function caseOf(ReconciliationRun $run, string $class, ?string $number = null): ReconciliationException
    {
        return CurrentOrganisation::run($this->team->id, fn () => ReconciliationException::query()->where('run_id', $run->getKey())->where('class', $class)->when($number, fn ($q) => $q->where('asset_number', $number))->firstOrFail());
    }

    /**
     * A verification project with one current record per given asset number => outcome (present, not_found), written straight in (the scan service is covered by P3).
     *
     * @param  array<string, string>  $results
     */
    protected function verified(array $results, array $unregisteredCodes = []): VerificationProject
    {
        return CurrentOrganisation::run($this->team->id, function () use ($results, $unregisteredCodes) {
            $project = VerificationProject::query()->create([
                'name' => 'Year-end count', 'status' => 'closed', 'period_start' => '2025-03-01', 'period_end' => '2025-03-20', 'created_by' => $this->uploader->id,
            ]);

            $make = fn (?int $assetId, string $code, string $outcome) => VerificationRecord::query()->create([
                'project_id' => $project->id, 'asset_id' => $assetId, 'scanned_code' => $code, 'outcome' => $outcome, 'is_current' => true, 'verified_by' => $this->uploader->id,
                'verified_at' => now(), 'received_at' => now(), 'device_id' => 'test', 'idempotency_key' => bin2hex(random_bytes(16)),
            ]);

            foreach ($results as $number => $outcome) {
                $make((int) Asset::query()->where('asset_number', $number)->value('id'), $number, $outcome);
            }

            foreach ($unregisteredCodes as $code) {
                $make(null, $code, 'unregistered');
            }

            return $project;
        });
    }
}
