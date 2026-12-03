<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\ReconClass;
use App\Models\ReconciliationException;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/** What the verification results and the year's additions add to a run. */
class VerificationAndAdditionsTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReconciliation();
    }

    protected function tearDown(): void
    {
        $this->tearDownReconciliation();
        parent::tearDown();
    }

    public function test_the_verification_results_are_set_against_finance(): void
    {
        $this->asset('V-1', ['acquisition_date' => '2018-01-01']);   // verified present
        $this->asset('V-2', ['acquisition_date' => '2018-01-01']);   // never scanned
        $this->asset('V-3', ['acquisition_date' => '2018-01-01']);   // reported not found
        $this->financialRegister([
            ['V-1', 10000, 8000, 'Asset V-1', '2018-01-01', '', 'CC1', 'no'], ['V-2', 10000, 8000, 'Asset V-2', '2018-01-01', '', 'CC1', 'no'], ['V-3', 10000, 8000, 'Asset V-3', '2018-01-01', '', 'CC1', 'no'],
        ]);
        $project = $this->verified(['V-1' => 'present', 'V-3' => 'not_found'], ['UNKNOWN-9']);

        $run = $this->reconcile(['verification_project_id' => $project->id]);
        $classes = $this->classes($run);

        $this->assertSame(1, $classes[ReconClass::NotVerified->value]);
        $this->assertSame(1, $classes[ReconClass::MissingButFinanciallyActive->value]);
        $this->assertSame(1, $classes[ReconClass::Unregistered->value]);
        $this->assertSame('V-2', $this->caseOf($run, 'not_verified')->asset_number);
        $this->assertSame('V-3', $this->caseOf($run, 'missing_but_financially_active')->asset_number);
        $this->assertSame('UNKNOWN-9', $this->caseOf($run, 'unregistered')->asset_number);
        $this->assertSame(['project' => 'Year-end count', 'not_verified' => 1, 'unregistered' => 1], $run->summary['verification']);
    }

    public function test_without_a_project_nothing_is_said_about_verification(): void
    {
        $this->asset('V-1', ['acquisition_date' => '2018-01-01']);
        $this->financialRegister([['V-1', 10000, 8000, 'Asset V-1', '2018-01-01', '', 'CC1', 'no']]);

        $run = $this->reconcile();

        $this->assertSame([], $this->classes($run));
        $this->assertNull($run->summary['verification']['project']);
    }

    public function test_the_additions_module_counts_every_figure_from_the_data(): void
    {
        $this->asset('AD-1', ['acquisition_date' => '2024-07-01', 'acquisition_cost_cents' => 1000000, 'serial_number' => 'S-1']);   // verified
        $this->asset('AD-2', ['acquisition_date' => '2024-08-01', 'acquisition_cost_cents' => 2000000, 'serial_number' => 'S-2']);   // not verified
        $this->asset('AD-3', ['acquisition_date' => '2024-09-01', 'acquisition_cost_cents' => 500000, 'serial_number' => 'S-3']);    // no financial record
        $this->asset('AD-4', ['acquisition_date' => '2024-10-01', 'acquisition_cost_cents' => 700000, 'serial_number' => 'S-2']);    // same serial as AD-2: a duplicate
        $this->asset('OLD-1', ['acquisition_date' => '2019-01-01']);                                                               // before the period
        $this->financialRegister([
            ['AD-1', 10000, 9000, 'Asset AD-1', '2024-07-01', '', 'CC1', 'no'], ['AD-2', 20000, 19000, 'Asset AD-2', '2024-08-01', '', 'CC1', 'no'],
            ['AD-4', 7000, 6000, 'Asset AD-4', '2024-10-01', '', 'CC1', 'no'], ['OLD-1', 10000, 8000, 'Asset OLD-1', '2019-01-01', '', 'CC1', 'no'],
        ]);
        $ledger = $this->ledger([['2100100', 'Computer equipment', 10000, 35000, 0, 0, 45000]]);
        $project = $this->verified(['AD-1' => 'present']);

        $run = $this->reconcile(['ledger_batch_id' => $ledger->id, 'verification_project_id' => $project->id]);
        $a = $run->summary['additions'];

        $this->assertSame(4, $a['register_count']);
        $this->assertSame(4200000, $a['register_cents']);
        $this->assertSame(3, $a['finance_count']);
        $this->assertSame(3500000, $a['ledger_cents']);
        $this->assertSame(700000, $a['value_difference_cents']);
        $this->assertSame(1, $a['verified']);
        $this->assertSame(3, $a['unverified']);
        $this->assertSame(1, $a['missing_financial_record']);
        $this->assertSame(1, $a['duplicates']);

        $classes = $this->classes($run);
        $this->assertSame(1, $classes[ReconClass::AdditionNotInFinance->value]);
        $this->assertSame(1, $classes[ReconClass::AdditionDuplicate->value]);
        $this->assertSame(1, $classes[ReconClass::AdditionsTotalDifference->value]);
        $this->assertTrue(CurrentOrganisation::run($this->team->id, fn () => ReconciliationException::query()->where('run_id', $run->id)->where('class', 'addition_not_in_finance')->firstOrFail()->is_addition));
        $this->assertSame('AD-3', $this->caseOf($run, 'addition_not_in_finance')->asset_number);
    }
}
