<?php

namespace Tests\Unit;

use App\Enums\ReconClass;
use App\Services\Reconciliation\Comparator;
use App\Services\Reconciliation\ReconciliationRules;
use PHPUnit\Framework\TestCase;

/**
 * Round 4: six rules of the matching engine could be changed (a boundary, a threshold, the base a tolerance is a percentage of) with no test failing. Each is pinned at
 * its edge: one step inside passes, one step outside is flagged.
 */
class ComparatorBoundariesTest extends TestCase
{
    /** @var array<string, int|bool> */
    private const RULES = ['cost_tolerance_cents' => 0, 'cost_tolerance_bp' => 0, 'value_tolerance_cents' => 0, 'value_tolerance_bp' => 0, 'date_tolerance_days' => 3];

    /** @param  array<string, mixed>  $asset @param  array<string, mixed>  $line @param  array<string, int|bool>  $rules @return list<string> */
    private function classes(array $asset, array $line, array $rules = self::RULES): array
    {
        $asset += ['id' => 1, 'asset_number' => 'A-1', 'description' => 'Dell laptop 14 inch', 'acquisition_date' => '2025-03-01', 'acquisition_cost_cents' => 100000, 'current_value_cents' => 80000, 'cost_centre_code' => 'CC1', 'lifecycle' => 'in_service', 'status' => 'active'];
        $line += ['id' => 1, 'asset_number' => 'A-1', 'description' => 'Dell laptop 14 inch', 'acquisition_date' => '2025-03-01', 'cost_cents' => 100000, 'carrying_value_cents' => 80000, 'cost_centre_code' => 'CC1', 'disposed' => false];

        return array_map(fn (array $d) => $d['class']->value, Comparator::differences($asset, $line, $rules));
    }

    public function test_the_tolerance_edge_is_inclusive(): void
    {
        $this->assertTrue(ReconciliationRules::within(100, 100000, 100, 0), 'a difference exactly equal to the allowance is inside');
        $this->assertFalse(ReconciliationRules::within(101, 100000, 100, 0));
        $this->assertTrue(ReconciliationRules::within(-1000, 100000, 0, 100), '1% of R1000 is R10, either sign');
        $this->assertFalse(ReconciliationRules::within(1001, 100000, 0, 100));
    }

    public function test_the_percentage_tolerance_is_taken_of_the_larger_side_for_cost_and_for_value(): void
    {
        $rules = ['cost_tolerance_bp' => 1000, 'value_tolerance_bp' => 1000] + self::RULES;

        // Finance holds the SMALLER cost: 10% of the larger (100000) is 10000, so a 10000 gap is inside; 10% of the smaller (90000) would be 9000 and flag it.
        $this->assertNotContains(ReconClass::CostDifference->value, $this->classes(['acquisition_cost_cents' => 100000], ['cost_cents' => 90000], $rules));
        $this->assertContains(ReconClass::CostDifference->value, $this->classes(['acquisition_cost_cents' => 100000], ['cost_cents' => 89999], $rules));
        $this->assertNotContains(ReconClass::ValueDifference->value, $this->classes(['current_value_cents' => 80000], ['carrying_value_cents' => 72000], $rules));
        $this->assertContains(ReconClass::ValueDifference->value, $this->classes(['current_value_cents' => 80000], ['carrying_value_cents' => 71999], $rules));
    }

    public function test_the_basis_point_tolerance_is_really_applied(): void
    {
        $with = ['cost_tolerance_bp' => 100] + self::RULES;

        $this->assertNotContains(ReconClass::CostDifference->value, $this->classes(['acquisition_cost_cents' => 100000], ['cost_cents' => 99000], $with));
        $this->assertContains(ReconClass::CostDifference->value, $this->classes(['acquisition_cost_cents' => 100000], ['cost_cents' => 99000], self::RULES), 'with no tolerance the same gap is a difference');
    }

    public function test_the_date_tolerance_edge_is_inclusive(): void
    {
        $this->assertNotContains(ReconClass::DateDifference->value, $this->classes([], ['acquisition_date' => '2025-03-04']), 'exactly 3 days apart is inside a 3 day tolerance');
        $this->assertNotContains(ReconClass::DateDifference->value, $this->classes([], ['acquisition_date' => '2025-02-26']));
        $this->assertContains(ReconClass::DateDifference->value, $this->classes([], ['acquisition_date' => '2025-03-05']));
    }

    public function test_the_description_threshold_flags_unrelated_text_and_not_a_near_match(): void
    {
        $this->assertNotContains(ReconClass::DescriptionDifference->value, $this->classes([], ['description' => 'Dell laptop 14 inch black']));
        $this->assertContains(ReconClass::DescriptionDifference->value, $this->classes(['description' => 'Dell laptop 14 inch'], ['description' => 'Xylophone orchestra stand']));
    }
}
