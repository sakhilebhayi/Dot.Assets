<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\ReconClass;
use App\Models\CostCentre;
use App\Models\ImportBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/** 50,000 assets against 50,000 financial lines: the planted differences are all found, it stays inside a memory bound, and it stays inside a time bound. */
class ScaleTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    private const N = 50000;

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

    public function test_fifty_thousand_assets_reconcile_inside_a_memory_and_time_bound(): void
    {
        $cc = (int) CostCentre::query()->forOrganisation($this->team->id)->where('code', 'CC1')->value('id');
        $batch = ImportBatch::query()->forceCreate([
            'organisation_id' => $this->team->id, 'kind' => ImportKind::FinancialRegister->value, 'status' => ImportStatus::Applied->value, 'original_name' => 'big.csv', 'stored_path' => 'x', 'file_hash' => str_repeat('a', 64),
            'size_bytes' => 1, 'format' => 'csv', 'options' => ['as_at' => '2025-03-31'], 'uploaded_by' => $this->uploader->id, 'applied_at' => now(),
        ]);

        $assets = [];
        $lines = [];
        $now = now()->toDateTimeString();

        for ($i = 1; $i <= self::N; $i++) {
            $number = sprintf('BIG-%06d', $i);
            $assets[] = [
                'organisation_id' => $this->team->id, 'asset_number' => $number, 'description' => 'Asset '.$number, 'lifecycle' => 'in_service', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned',
                'acquisition_cost_cents' => 1000000, 'current_value_cents' => 800000, 'acquisition_date' => '2020-06-01', 'cost_centre_id' => $cc, 'created_by' => $this->uploader->id, 'pending_approval' => false,
                'depreciation_method' => 'none', 'salvage_value_cents' => 0, 'created_at' => $now, 'updated_at' => $now,
            ];

            // 200 are not in finance, and finance has 200 the register lacks.
            if ($i % 250 !== 0) {
                $lines[] = [
                    'organisation_id' => $this->team->id, 'batch_id' => $batch->id, 'as_at' => '2025-03-31', 'asset_number' => $number, 'description' => 'Asset '.$number, 'acquisition_date' => '2020-06-01',
                    'cost_cents' => $i % 100 === 0 ? 1100000 : 1000000, 'accumulated_depreciation_cents' => 200000, 'carrying_value_cents' => 800000, 'cost_centre_code' => 'CC1', 'disposed' => false,
                ];
            }

            if ($i % 250 === 0) {
                $lines[] = [
                    'organisation_id' => $this->team->id, 'batch_id' => $batch->id, 'as_at' => '2025-03-31', 'asset_number' => sprintf('FIN-%06d', $i), 'description' => 'Finance only '.$i, 'acquisition_date' => '2021-01-01',
                    'cost_cents' => 5000, 'accumulated_depreciation_cents' => 0, 'carrying_value_cents' => 5000, 'cost_centre_code' => 'CC1', 'disposed' => false,
                ];
            }

            if (count($assets) === 1000) {
                DB::table('assets')->insert($assets);
                DB::table('financial_register_lines')->insert($lines);
                $assets = [];
                $lines = [];
            }
        }

        $this->assertSame(self::N, DB::table('assets')->count());

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = microtime(true);

        $run = $this->reconcile();

        $seconds = microtime(true) - $started;
        $peakMegabytes = (memory_get_peak_usage() - $before) / 1048576;
        $classes = $this->classes($run);

        // 200 assets with no line (every 250th), 200 finance-only lines, and a cost that differs on every 100th that has a line (500 less the 100 that are also every 250th).
        $this->assertSame(200, $classes[ReconClass::MissingInFinance->value]);
        $this->assertSame(200, $classes[ReconClass::MissingInRegister->value]);
        $this->assertSame(400, $classes[ReconClass::CostDifference->value]);
        $this->assertSame(self::N - 200, $run->summary['matched']);
        $this->assertLessThan(80, $peakMegabytes, 'peak memory above the start of the run: '.round($peakMegabytes).' MB');
        $this->assertLessThan(120, $seconds, 'the run took '.round($seconds).' s');
    }
}
