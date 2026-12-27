<?php

namespace Tests\Feature\Register;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/** Round 3 review F7: the register export reads the five lookup tables once, not once per chunk of rows, and still names every category, department, place and person. */
class AssetExportQueriesTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_the_export_names_every_lookup_and_does_not_query_per_row_or_per_chunk(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $s = $this->structure($team);

        foreach (range(1, 5) as $n) {
            $this->approvedAsset($team, $manager, $approver, [
                'description' => "Rack {$n}", 'category_id' => $s['category']->id, 'department_id' => $s['department']->id, 'cost_centre_id' => $s['cost_centre']->id,
                'location_id' => $s['location']->id, 'custodian_id' => $s['custodian']->id,
            ]);
        }

        $this->actingAs($manager);
        DB::enableQueryLog();
        $csv = $this->get('/assets-export')->assertOk()->streamedContent();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(6, substr_count($csv, "\n"), 'a header and five rows');
        $this->assertSame(5, substr_count($csv, 'IT equipment'));
        $this->assertSame(5, substr_count($csv, 'Finance'));
        $this->assertSame(10, substr_count($csv, 'Head office'), 'the cost centre and the location are both called that');
        $this->assertSame(5, substr_count($csv, 'Pat Custodian'));
        $this->assertLessThan(40, $queries, "the export ran {$queries} queries for five rows");
    }
}
