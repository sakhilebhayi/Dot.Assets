<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Enums\ImportKind;
use App\Enums\ReconClass;
use App\Models\LedgerLine;
use App\Models\ReconciliationRun;
use Illuminate\Support\Facades\DB;

/**
 * The ledger side of a run (spec section 10). For every line of the general ledger and of the annual statement: opening + additions - disposals -
 * depreciation must equal the closing balance (a difference is shown and becomes a case). For the general ledger the closing balance is also set against what
 * the financial register and the asset register hold for the same GL account, and, when a statement of the year before is given, the statement's closing
 * balance must carry into the ledger's opening balance.
 */
class RollForward
{
    /**
     * @param  array<string, int|bool>  $rules
     * @return array<string, mixed>
     */
    public function run(ReconciliationRun $run, ExceptionSink $sink, array $rules): array
    {
        $summary = ['lines' => 0, 'variances' => 0, 'ledger_differences' => 0, 'continuity_breaks' => 0, 'note' => null];
        $tolerance = (int) $rules['rollforward_tolerance_cents'];

        $sources = array_filter([ImportKind::GeneralLedger->value => $run->ledger_batch_id, ImportKind::AnnualFinancialStatement->value => $run->statement_batch_id]);

        if ($sources === []) {
            $summary['note'] = 'No ledger or statement was chosen for this run.';

            return $summary;
        }

        $financeSums = $this->financeRegisterByAccount($run);
        $registerSums = $this->registerByAccount($run);
        $financeHasAccounts = $financeSums !== [] || $this->financeHasAccounts($run);

        /** @var array<string, int> $statementClosing */
        $statementClosing = [];

        if ($run->statement_batch_id !== null) {
            foreach (LedgerLine::query()->forOrganisation($run->organisation_id)->where('batch_id', $run->statement_batch_id)->get() as $line) {
                $statementClosing[$this->key($line->gl_account, $line->asset_class)] = $line->closing_cents;
            }
        }

        $rows = [];

        foreach ($sources as $source => $batchId) {
            foreach (LedgerLine::query()->forOrganisation($run->organisation_id)->where('batch_id', $batchId)->orderBy('gl_account')->orderBy('asset_class')->get() as $line) {
                $summary['lines']++;
                $expected = $line->opening_cents + $line->additions_cents - $line->disposals_cents - $line->depreciation_cents;
                $variance = $line->closing_cents - $expected;
                $label = mb_substr('GL '.$line->gl_account.': '.$line->asset_class, 0, 80);
                $account = mb_strtolower($line->gl_account);
                $finance = null;
                $register = null;
                $continuity = null;

                if (abs($variance) > $tolerance) {
                    $summary['variances']++;
                    $sink->add(
                        ReconClass::RollForwardVariance, $label,
                        ['source' => $source, 'opening' => $line->opening_cents, 'additions' => $line->additions_cents, 'disposals' => $line->disposals_cents, 'depreciation' => $line->depreciation_cents, 'closing' => $line->closing_cents, 'expected_closing' => $expected],
                        null, null, $line->closing_cents, $expected,
                    );
                }

                if ($source === ImportKind::GeneralLedger->value) {
                    if ($financeHasAccounts) {
                        $finance = $financeSums[$account] ?? 0;

                        if (abs($line->closing_cents - $finance) > $tolerance) {
                            $summary['ledger_differences']++;
                            $sink->add(ReconClass::LedgerDifference, $label, ['source' => $source, 'ledger_closing' => $line->closing_cents, 'financial_register' => $finance, 'asset_register' => $registerSums[$account] ?? null], null, null, $line->closing_cents, $finance);
                        }
                    }

                    $register = $registerSums[$account] ?? null;
                    $previous = $statementClosing[$this->key($line->gl_account, $line->asset_class)] ?? null;

                    if ($previous !== null) {
                        $continuity = $line->opening_cents - $previous;

                        if (abs($continuity) > $tolerance) {
                            $summary['continuity_breaks']++;
                            $sink->add(ReconClass::ContinuityBreak, $label, ['statement_closing' => $previous, 'ledger_opening' => $line->opening_cents], null, null, $line->opening_cents, $previous);
                        }
                    }
                }

                $rows[] = [
                    'organisation_id' => $run->organisation_id, 'run_id' => $run->getKey(), 'source' => $source, 'gl_account' => $line->gl_account, 'asset_class' => $line->asset_class,
                    'opening_cents' => $line->opening_cents, 'additions_cents' => $line->additions_cents, 'disposals_cents' => $line->disposals_cents, 'depreciation_cents' => $line->depreciation_cents,
                    'closing_cents' => $line->closing_cents, 'expected_closing_cents' => $expected, 'variance_cents' => $variance, 'continuity_cents' => $continuity,
                    'finance_register_cents' => $finance, 'register_cents' => $register,
                ];
            }
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('reconciliation_rollforward')->insert($chunk);
        }

        if (isset($sources[ImportKind::GeneralLedger->value]) && ! $financeHasAccounts) {
            $summary['note'] = 'The financial register has no GL accounts, so the ledger could not be set against it.';
        }

        return $summary;
    }

    private function key(string $account, string $class): string
    {
        return mb_strtolower(trim($account)).'|'.mb_strtolower(trim($class));
    }

    /** @return array<string, int> lower-case GL account => carrying value of the financial register lines that are not disposed */
    private function financeRegisterByAccount(ReconciliationRun $run): array
    {
        $out = [];

        $rows = DB::table('financial_register_lines')->where('organisation_id', $run->organisation_id)->where('batch_id', $run->financial_batch_id)->where('disposed', false)->whereNotNull('gl_account')
            ->selectRaw('lower(gl_account) as account, sum(carrying_value_cents) as total')->groupByRaw('lower(gl_account)')->get();

        foreach ($rows as $row) {
            $out[(string) $row->account] = (int) $row->total;
        }

        return $out;
    }

    private function financeHasAccounts(ReconciliationRun $run): bool
    {
        return DB::table('financial_register_lines')->where('organisation_id', $run->organisation_id)->where('batch_id', $run->financial_batch_id)->whereNotNull('gl_account')->exists();
    }

    /** @return array<string, int> lower-case GL account => current value of the assets in the register that carry it */
    private function registerByAccount(ReconciliationRun $run): array
    {
        $out = [];

        $rows = DB::table('assets')->where('organisation_id', $run->organisation_id)->whereNull('archived_at')->where('lifecycle', '!=', AssetLifecycle::Disposed->value)->whereNotNull('gl_account')
            ->selectRaw('lower(gl_account) as account, sum(current_value_cents) as total')->groupByRaw('lower(gl_account)')->get();

        foreach ($rows as $row) {
            $out[(string) $row->account] = (int) $row->total;
        }

        return $out;
    }
}
