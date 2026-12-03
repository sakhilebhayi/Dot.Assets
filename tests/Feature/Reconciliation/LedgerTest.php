<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\ReconClass;
use App\Models\Asset;
use App\Models\ImportBatch;
use App\Models\LedgerLine;
use App\Models\RollForwardLine;
use App\Services\Import\ImportRunner;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/** The general ledger and the annual statement as import kinds, the roll-forward, the ledger against the registers, and the carry from one year to the next. */
class LedgerTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReconciliation();
        $this->asset('L-1');
        $this->financialRegister([['L-1', 10000, 8000, 'Asset L-1', '2024-06-01', '2100100', 'CC1', 'no']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReconciliation();
        parent::tearDown();
    }

    public function test_a_ledger_is_imported_as_a_snapshot_and_the_register_is_not_touched(): void
    {
        $assets = Asset::query()->forOrganisation($this->team->id)->count();
        $batch = $this->ledger([['2100100', 'Computer equipment', 10000, 3000, 500, 2500, 10000]]);

        $this->assertSame(ImportStatus::Applied, $batch->status);
        $this->assertSame($assets, Asset::query()->forOrganisation($this->team->id)->count());

        $line = CurrentOrganisation::run($this->team->id, fn () => LedgerLine::query()->where('batch_id', $batch->id)->firstOrFail());
        $this->assertSame(1000000, $line->opening_cents);
        $this->assertSame(50000, $line->disposals_cents);
        $this->assertSame('general_ledger', $line->source);
        $this->assertSame('2025-03-31', $line->period_end->toDateString());
        $this->assertSame('2024-04-01', $line->period_start->toDateString());
    }

    public function test_bracketed_and_negative_disposals_are_read_as_the_amount_taken_off(): void
    {
        $batch = $this->ledger([['2100100', 'Computer equipment', 10000, 3000, '(500)', '-2500', 10000]]);

        $line = CurrentOrganisation::run($this->team->id, fn () => LedgerLine::query()->where('batch_id', $batch->id)->firstOrFail());

        $this->assertSame(50000, $line->disposals_cents);
        $this->assertSame(250000, $line->depreciation_cents);
    }

    public function test_a_file_needs_the_date_it_is_as_at(): void
    {
        $this->expectException(ValidationException::class);

        CurrentOrganisation::run($this->team->id, function (): void {
            $runner = app(ImportRunner::class);
            $batch = $runner->upload($this->uploader, $this->csvFile("gl_account,asset_class,opening,closing\n2100100,Computers,1,1\n"), ImportKind::GeneralLedger);
            $runner->saveMapping($this->uploader, $batch, ['gl_account' => 'gl_account', 'asset_class' => 'asset_class', 'opening' => 'opening', 'closing' => 'closing'], []);
        });
    }

    public function test_a_line_that_does_not_roll_forward_is_a_warning_in_the_import_and_a_case_in_the_run(): void
    {
        $batch = $this->ledger([['2100100', 'Computer equipment', 10000, 3000, 500, 2500, 10050]]);

        $this->assertSame(1, $batch->warning_rows);

        $run = $this->reconcile(['ledger_batch_id' => $batch->id]);
        $line = CurrentOrganisation::run($this->team->id, fn () => RollForwardLine::query()->where('run_id', $run->id)->firstOrFail());

        $this->assertSame(1, $this->classes($run)[ReconClass::RollForwardVariance->value]);
        $this->assertSame(1000000 + 300000 - 50000 - 250000, $line->expected_closing_cents);
        $this->assertSame(5000, $line->variance_cents);
    }

    public function test_a_ledger_that_adds_up_and_agrees_with_the_registers_raises_nothing_of_its_own(): void
    {
        // Finance holds R8 000 for account 2100100; the ledger closes at R8 000.
        $batch = $this->ledger([['2100100', 'Computer equipment', 9000, 1000, 500, 1500, 8000]]);

        $classes = $this->classes($this->reconcile(['ledger_batch_id' => $batch->id]));

        $this->assertArrayNotHasKey(ReconClass::RollForwardVariance->value, $classes);
        $this->assertArrayNotHasKey(ReconClass::LedgerDifference->value, $classes);
    }

    public function test_the_ledger_closing_is_set_against_the_financial_register(): void
    {
        $batch = $this->ledger([['2100100', 'Computer equipment', 9000, 1000, 500, 1500, 8000], ['2100200', 'Furniture', 1000, 0, 0, 100, 900]]);

        $run = $this->reconcile(['ledger_batch_id' => $batch->id]);
        $case = $this->caseOf($run, 'ledger_difference');

        $this->assertSame(1, $this->classes($run)[ReconClass::LedgerDifference->value], 'account 2100200 has nothing in the financial register');
        $this->assertStringContainsString('2100200', $case->asset_number);
        $this->assertSame(90000, $case->register_cents);
        $this->assertSame(0, $case->finance_cents);
    }

    public function test_last_years_statement_must_carry_into_this_years_opening(): void
    {
        $statement = $this->ledger([['2100100', 'Computer equipment', 9500, 0, 0, 500, 9000]], ImportKind::AnnualFinancialStatement, '2024-03-31', '2023-04-01');
        $ledger = $this->ledger([['2100100', 'Computer equipment', 9100, 1000, 500, 1600, 8000]]);

        $run = $this->reconcile(['ledger_batch_id' => $ledger->id, 'statement_batch_id' => $statement->id]);
        $case = $this->caseOf($run, 'continuity_break');
        $line = CurrentOrganisation::run($this->team->id, fn () => RollForwardLine::query()->where('run_id', $run->id)->where('source', 'general_ledger')->firstOrFail());

        $this->assertSame(10000, $line->continuity_cents, 'the ledger opens R100 above the statement\'s closing');
        $this->assertSame(910000, $case->register_cents);
        $this->assertSame(900000, $case->finance_cents);
        $this->assertSame(2, CurrentOrganisation::run($this->team->id, fn () => RollForwardLine::query()->where('run_id', $run->id)->count()), 'the statement is checked too');
    }

    public function test_a_snapshot_a_run_was_made_from_cannot_be_rolled_back(): void
    {
        $batch = $this->ledger([['2100100', 'Computer equipment', 9000, 1000, 500, 1500, 8000]]);
        $this->reconcile(['ledger_batch_id' => $batch->id]);

        $this->expectException(ValidationException::class);

        CurrentOrganisation::run($this->team->id, fn () => app(ImportRunner::class)->rollback($this->admin, ImportBatch::query()->findOrFail($batch->id), 'tidying up'));
    }
}
