<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\ReconClass;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRule;
use App\Services\Reconciliation\ReconciliationRules;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/**
 * The matching engine against a planted-differences fixture (synthetic): each line below has ONE planted difference (or none), and the run has to find
 * exactly those, by the layer the rules say, and nothing else.
 */
class MatchingTest extends TestCase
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

    /** The register of the fixture. */
    private function plantRegister(): void
    {
        $this->asset('A-001');                                                                   // agrees
        $this->asset('A-002', ['acquisition_cost_cents' => 2000000, 'current_value_cents' => 1500000]);  // finance says 21 000
        $this->asset('A-003', ['current_value_cents' => 500000]);                                // finance says 4 000
        $this->asset('A-004', ['cc' => 'CC1']);                                                  // finance says CC2
        $this->asset('A-005', ['acquisition_date' => '2019-01-01']);                             // not in finance (acquired before the period, so not an addition)
        $this->asset('A-007');                                                                   // finance says disposed
        $this->asset('A-008', ['serial_number' => 'SN-777']);
        $this->asset('A-009', ['serial_number' => 'sn-777']);                                    // the same serial, other capitals
        $this->asset('A-010', ['barcode' => 'BC-0010']);                                         // finance knows it by its barcode
        $this->asset('A-011', ['description' => 'Dell Latitude laptop 14 inch', 'acquisition_cost_cents' => 1500000, 'current_value_cents' => 1200000, 'acquisition_date' => '2025-03-01']);
        $this->asset('X-1');
        $this->asset('x-1');                                                                     // register numbers that differ only by capitals
    }

    private function plantFinance(): void
    {
        $this->financialRegister([
            ['A-001', 10000, 8000, 'Asset A-001', '2024-06-01', '', 'CC1', 'no'],
            ['A-002', 21000, 15000, 'Asset A-002', '2024-06-01', '', 'CC1', 'no'],
            ['A-003', 10000, 4000, 'Asset A-003', '2024-06-01', '', 'CC1', 'no'],
            ['A-004', 10000, 8000, 'Asset A-004', '2024-06-01', '', 'CC2', 'no'],
            ['F-006', 5000, 4000, 'Finance only thing', '2024-06-01', '', 'CC1', 'no'],
            ['A-007', 10000, 0, 'Asset A-007', '2024-06-01', '', 'CC1', 'yes'],
            ['A-008', 10000, 8000, 'Asset A-008', '2024-06-01', '', 'CC1', 'no'],
            ['A-009', 10000, 8000, 'Asset A-009', '2024-06-01', '', 'CC1', 'no'],
            ['BC-0010', 10000, 8000, 'Asset A-010', '2024-06-01', '', 'CC1', 'no'],
            ['LAP-0011', 15000, 12000, 'Dell Latitude laptop 14 inch', '2025-03-01', '', 'CC1', 'no'],
            ['X-1', 10000, 8000, 'Asset X-1', '2024-06-01', '', 'CC1', 'no'],
        ]);
    }

    public function test_the_run_finds_exactly_the_planted_differences(): void
    {
        $this->plantRegister();
        $this->plantFinance();

        $run = $this->reconcile();
        $classes = $this->classes($run);

        $this->assertSame(1, $classes[ReconClass::CostDifference->value] ?? 0);
        $this->assertSame(1, $classes[ReconClass::ValueDifference->value] ?? 0);
        $this->assertSame(1, $classes[ReconClass::CostCentreDifference->value] ?? 0);
        $this->assertSame(1, $classes[ReconClass::MissingInFinance->value] ?? 0, 'A-005');
        $this->assertSame(1, $classes[ReconClass::MissingInRegister->value] ?? 0, 'F-006');
        $this->assertSame(1, $classes[ReconClass::DisposedButPresent->value] ?? 0, 'A-007');
        $this->assertSame(1, $classes[ReconClass::DuplicateSerial->value] ?? 0);
        $this->assertSame(1, $classes[ReconClass::DuplicateNumber->value] ?? 0, 'X-1 and x-1');
        $this->assertSame(1, $classes[ReconClass::PossibleMatch->value] ?? 0, 'A-011 and LAP-0011');

        $this->assertSame('A-005', $this->caseOf($run, 'missing_in_finance')->asset_number);
        $this->assertSame('F-006', $this->caseOf($run, 'missing_in_register')->asset_number);
        $this->assertSame(-100000, $this->caseOf($run, 'cost_difference')->difference_cents);
        $this->assertSame('A-002', $this->caseOf($run, 'cost_difference')->asset_number);
    }

    public function test_the_layers_say_how_each_pair_was_found(): void
    {
        $this->plantRegister();
        $this->plantFinance();

        $summary = $this->reconcile()->summary;

        $this->assertSame(1, $summary['by_layer']['barcode'], 'BC-0010 is the barcode of A-010');
        $this->assertGreaterThanOrEqual(8, $summary['by_layer']['asset_number']);
        $this->assertSame(1, $summary['possible']['found']);
        $this->assertSame(0, $summary['possible']['auto_linked'], 'a guess is never merged by itself');
    }

    public function test_a_possible_match_is_scored_and_never_merged_without_a_person(): void
    {
        $this->plantRegister();
        $this->plantFinance();

        $case = $this->caseOf($this->reconcile(), 'possible_match');

        $this->assertSame('LAP-0011', $case->asset_number);
        $this->assertSame('fuzzy', $case->match_layer);
        $this->assertGreaterThanOrEqual(90, $case->confidence);
        $this->assertSame('A-011', CurrentOrganisation::run($this->team->id, fn () => $case->asset->asset_number));
        $this->assertSame('high', $case->detail['level']);
    }

    public function test_an_automatic_threshold_links_a_close_match_and_compares_it_like_any_other(): void
    {
        $this->plantRegister();
        $this->plantFinance();
        CurrentOrganisation::run($this->team->id, fn () => app(ReconciliationRules::class)->save($this->admin, ['auto_link_threshold' => 95] + ReconciliationRules::DEFAULTS));

        $run = $this->reconcile();
        $classes = $this->classes($run);

        $this->assertArrayNotHasKey(ReconClass::PossibleMatch->value, $classes);
        $this->assertSame(1, $run->summary['possible']['auto_linked']);
        $this->assertSame(1, $run->summary['by_layer']['fuzzy']);
    }

    public function test_turning_a_layer_off_changes_what_is_found(): void
    {
        $this->plantRegister();
        $this->plantFinance();
        CurrentOrganisation::run($this->team->id, fn () => app(ReconciliationRules::class)->save($this->admin, ['match_barcode' => false, 'match_fuzzy' => false] + ReconciliationRules::DEFAULTS));

        $classes = $this->classes($this->reconcile());

        $this->assertSame(3, $classes[ReconClass::MissingInRegister->value], 'F-006, BC-0010 and LAP-0011 now have no asset');
        $this->assertArrayNotHasKey(ReconClass::PossibleMatch->value, $classes);
    }

    public function test_an_amount_inside_the_tolerance_is_not_a_difference(): void
    {
        $this->asset('T-1', ['acquisition_cost_cents' => 1000050, 'current_value_cents' => 800000]);
        $this->financialRegister([['T-1', 10000, 8000, 'Asset T-1', '2024-06-01', '', 'CC1', 'no']]);

        $this->assertSame([], $this->classes($this->reconcile()), 'R0.50 is inside the default R1.00 tolerance');
    }

    public function test_an_amount_just_outside_the_tolerance_is_a_difference(): void
    {
        $this->asset('T-1', ['acquisition_cost_cents' => 1000101, 'current_value_cents' => 800000]);
        $this->financialRegister([['T-1', 10000, 8000, 'Asset T-1', '2024-06-01', '', 'CC1', 'no']]);

        $this->assertSame([ReconClass::CostDifference->value => 1], $this->classes($this->reconcile()), 'R1.01 is outside it');
    }

    public function test_a_percentage_tolerance_widens_the_allowance(): void
    {
        $this->asset('T-1', ['acquisition_cost_cents' => 1050000, 'current_value_cents' => 800000]);
        $this->financialRegister([['T-1', 10000, 8000, 'Asset T-1', '2024-06-01', '', 'CC1', 'no']]);
        CurrentOrganisation::run($this->team->id, fn () => app(ReconciliationRules::class)->save($this->admin, ['cost_tolerance_bp' => 600] + ReconciliationRules::DEFAULTS));

        $this->assertSame([], $this->classes($this->reconcile()), '5% inside a 6% tolerance');
    }

    public function test_the_rules_are_copied_into_the_run_and_later_changes_do_not_touch_it(): void
    {
        $this->asset('T-1');
        $this->financialRegister([['T-1', 10000, 8000, 'Asset T-1', '2024-06-01', '', 'CC1', 'no']]);
        $run = $this->reconcile();

        CurrentOrganisation::run($this->team->id, fn () => app(ReconciliationRules::class)->save($this->admin, ['cost_tolerance_cents' => 999] + ReconciliationRules::DEFAULTS));

        $this->assertSame(100, $run->refresh()->rules['cost_tolerance_cents']);
        $this->assertSame(999, CurrentOrganisation::run($this->team->id, fn () => ReconciliationRule::query()->first()->cost_tolerance_cents));
    }

    public function test_a_finance_number_two_lines_share_is_a_duplicate_and_not_matched_twice(): void
    {
        $this->asset('D-1');
        $batch = $this->financialRegister([['D-1', 10000, 8000, 'Asset D-1', '2024-06-01', '', 'CC1', 'no']]);
        // The import refuses a number twice in one file, so a second line (which an older or hand-made load could hold) is put in beside it.
        DB::table('financial_register_lines')->insert([
            'organisation_id' => $this->team->id, 'batch_id' => $batch->id, 'as_at' => '2025-03-31', 'asset_number' => 'd-1', 'cost_cents' => 1000000, 'accumulated_depreciation_cents' => 0,
            'carrying_value_cents' => 800000, 'disposed' => false,
        ]);

        $classes = $this->classes($this->reconcile());

        $this->assertSame(1, $classes[ReconClass::DuplicateNumber->value]);
        $this->assertArrayNotHasKey(ReconClass::MissingInFinance->value, $classes);
    }

    public function test_an_invalid_finance_line_is_listed_on_its_own(): void
    {
        $this->asset('V-1');
        $this->financialRegister([['V-1', 5000, 8000, 'Asset V-1', '2024-06-01', '', 'CC1', 'no']]);

        $case = $this->caseOf($this->reconcile(), 'invalid');

        $this->assertStringContainsString('more than the cost', $case->detail['reasons'][0]);
    }

    public function test_the_same_inputs_give_the_same_cases_whatever_the_order_the_data_came_in(): void
    {
        $this->plantRegister();
        $this->plantFinance();
        $first = $this->reconcile();
        $second = $this->reconcile([], true);

        $this->assertSame($this->classes($first), $this->classes($second));
        $key = fn ($run) => ReconciliationException::query()->where('run_id', $run->id)->orderBy('class')->orderBy('asset_number')->get()->map(fn ($e) => $e->class->value.'|'.$e->asset_number.'|'.$e->difference_cents.'|'.$e->confidence)->all();
        $this->assertSame(CurrentOrganisation::run($this->team->id, fn () => $key($first)), CurrentOrganisation::run($this->team->id, fn () => $key($second)));
    }
}
