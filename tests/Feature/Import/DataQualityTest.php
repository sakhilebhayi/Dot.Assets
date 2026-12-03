<?php

namespace Tests\Feature\Import;

use App\Enums\ImportKind;
use App\Models\Asset;
use App\Models\Location;
use App\Services\Quality\DataQuality;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** The data-quality checks over the live register: real counts, a score only for what can be measured, and the finance match once a financial register is in. */
class DataQualityTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImports();
    }

    protected function tearDown(): void
    {
        $this->tearDownImports();
        parent::tearDown();
    }

    private function report(): array
    {
        return CurrentOrganisation::run($this->team->id, fn () => app(DataQuality::class)->run());
    }

    /** @return array<string, int> */
    private function counts(array $report): array
    {
        return collect($report['checks'])->mapWithKeys(fn ($c) => [$c['key'] => $c['count']])->all();
    }

    private function seedRegister(): void
    {
        $csv = "Asset number,Description,Serial number,Category,Department,Cost centre,Location,Custodian,Acquisition date,Acquisition cost\n"
            ."Q-1,Complete asset,S-1,IT,FIN,CC1,HQ,E1001,01/01/2025,1000\n"
            ."Q-2,Missing a lot,S-2,,,,,,,0\n"
            ."Q-3,Shares a serial,S-1,IT,FIN,CC1,HQ,E1001,01/01/2025,1000\n"
            ."q-3 odd,Odd number,S-4,IT,FIN,CC1,HQ,E1001,01/01/2025,1000\n"
            ."Q-5,Cost centre of another department,S-5,IT,OPS,CC1,HQ,E1001,01/01/2025,1000\n";
        $this->imported($this->csvFile($csv, 'quality.csv'), ImportKind::AssetRegister, [
            'asset_number' => 'Asset number', 'description' => 'Description', 'serial_number' => 'Serial number', 'category' => 'Category', 'department' => 'Department',
            'cost_centre' => 'Cost centre', 'location' => 'Location', 'custodian' => 'Custodian', 'acquisition_date' => 'Acquisition date', 'acquisition_cost' => 'Acquisition cost',
        ]);
    }

    public function test_an_empty_register_has_no_score(): void
    {
        $report = $this->report();

        $this->assertSame(0, $report['assets']);
        $this->assertNull($report['score']);
        $this->actingAs($this->approver)->get('/quality')->assertOk()->assertSee('There is nothing to check yet');
    }

    public function test_the_counts_are_the_real_counts(): void
    {
        $this->seedRegister();
        $report = $this->report();
        $c = $this->counts($report);

        $this->assertSame(5, $report['assets']);
        $this->assertSame(1, $c['missing_category_id']);
        $this->assertSame(1, $c['missing_department_id']);
        $this->assertSame(1, $c['missing_cost_centre_id']);
        $this->assertSame(1, $c['missing_location_id']);
        $this->assertSame(1, $c['missing_custodian_id']);
        $this->assertSame(1, $c['missing_acquisition_date']);
        $this->assertSame(1, $c['missing_cost']);
        $this->assertSame(2, $c['duplicate_serial'], 'Q-1 and Q-3 share S-1');
        $this->assertSame(1, $c['invalid_number'], '"q-3 odd" has a space');
        $this->assertSame(1, $c['conflicting'], 'Q-5: cost centre CC1 is Finance, the asset says Operations');
        $this->assertSame(0, $c['archived_location']);
    }

    public function test_the_score_is_an_average_of_the_parts_that_can_be_measured(): void
    {
        $this->seedRegister();
        $report = $this->report();
        $parts = collect($report['components'])->keyBy('key');

        // Completeness: 7 facts per asset, 5 assets, 7 facts missing on Q-2.
        $this->assertSame((int) round(100 * (35 - 7) / 35), $parts['completeness']['percent']);
        $this->assertSame((int) round(100 * (5 - 2) / 5), $parts['uniqueness']['percent']);
        $this->assertSame((int) round(100 * (5 - 1) / 5), $parts['location']['percent']);
        $this->assertNull($parts['financial']['percent'], 'no financial register yet');
        $this->assertNull($parts['verification']['percent'], 'verification arrives in P3');
        $this->assertSame((int) round(($parts['completeness']['percent'] + $parts['uniqueness']['percent'] + $parts['location']['percent']) / 3), $report['score']);
    }

    public function test_a_location_that_was_archived_is_found(): void
    {
        $this->seedRegister();
        CurrentOrganisation::run($this->team->id, fn () => Location::query()->where('code', 'HQ')->update(['archived_at' => now()]));

        $c = $this->counts($this->report());

        $this->assertSame(4, $c['archived_location']);
    }

    public function test_archived_and_waiting_assets_are_not_counted(): void
    {
        $this->seedRegister();
        CurrentOrganisation::run($this->team->id, function (): void {
            Asset::query()->where('asset_number', 'Q-2')->update(['archived_at' => now()]);
            app(AssetChanges::class)->create($this->uploader, ['description' => 'Waiting', 'asset_number' => 'W-1']);
        });

        $this->assertSame(4, $this->report()['assets']);
    }

    public function test_a_financial_register_gives_the_finance_match_and_its_checks(): void
    {
        $this->seedRegister();
        $csv = "Asset number,Cost\nQ-1,1000\nQ-3,999\nGHOST-1,500\n";
        $this->imported($this->csvFile($csv, 'finance.csv'), ImportKind::FinancialRegister, ['asset_number' => 'Asset number', 'cost' => 'Cost'], ['as_at' => '2025-03-31']);

        $report = $this->report();
        $c = $this->counts($report);
        $parts = collect($report['components'])->keyBy('key');

        $this->assertSame(2, $report['financial']['lines'] - 1, 'three lines');
        $this->assertSame(3, $c['finance_missing'], 'Q-2, "q-3 odd" and Q-5 are not in the finance register');
        $this->assertSame(1, $c['finance_unknown'], 'GHOST-1 is only in the finance register');
        $this->assertSame(1, $c['finance_cost'], 'Q-3 costs 1000 here and 999 there');
        $this->assertSame((int) round(100 * 1 / 5), $parts['financial']['percent'], 'only Q-1 agrees');
    }

    public function test_the_page_shows_the_score_the_parts_and_examples_that_link_to_the_assets(): void
    {
        $this->seedRegister();

        $page = $this->actingAs($this->approver)->get('/quality')->assertOk()->assertSee('Register quality')->assertSee('Completeness')->assertSee('Not measured')->assertSee('Duplicate serial numbers');

        $asset = CurrentOrganisation::run($this->team->id, fn () => Asset::query()->where('asset_number', 'Q-3')->firstOrFail());
        $page->assertSee('/assets/'.$asset->id, false);
    }
}
