<?php

namespace Tests\Feature\Import;

use App\Enums\ImportKind;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\FinancialRegisterLine;
use App\Models\ImportIssue;
use App\Models\Location;
use App\Services\Import\ImportRunner;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** Locations, custodians, cost centres and the financial register: the other kinds of file, through the same flow. */
class StructureAndFinancialImportTest extends TestCase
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

    private function in(callable $callback): mixed
    {
        return CurrentOrganisation::run($this->team->id, $callback);
    }

    public function test_locations_nest_with_parents_first_and_get_their_depth(): void
    {
        $batch = $this->imported($this->uploadedFixture('locations.csv'), ImportKind::Locations, ['code' => 'Code', 'name' => 'Name', 'parent' => 'Inside']);

        $this->assertSame([2, 1, 0], [$batch->create_count, $batch->unchanged_count, $batch->error_rows], 'HQ is already there with the same name');

        $this->in(function (): void {
            $room = Location::query()->where('code', 'HQ-1F-A')->firstOrFail();
            $this->assertSame(2, $room->depth);
            $this->assertSame('HQ-1F', Location::query()->find($room->parent_id)->code);
        });
    }

    public function test_a_parent_that_comes_later_or_does_not_exist_is_an_error(): void
    {
        $csv = "Code,Name,Inside\nB,Second,A\nA,First,\nC,Third,NOPE\nD,Loop,D\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::Locations, ['code' => 'Code', 'name' => 'Name', 'parent' => 'Inside']);

        $codes = ImportIssue::query()->where('batch_id', $batch->id)->pluck('code', 'row_number')->all();

        $this->assertSame('unknown_reference', $codes[2]);
        $this->assertSame('unknown_reference', $codes[4]);
        $this->assertSame('cycle', $codes[5]);
        $this->assertArrayNotHasKey(3, $codes);
    }

    public function test_nesting_deeper_than_five_levels_is_refused(): void
    {
        $rows = "Code,Name,Inside\nL0,Level 0,\n";

        foreach (range(1, 6) as $n) {
            $rows .= 'L'.$n.',Level '.$n.',L'.($n - 1)."\n";
        }

        $batch = $this->checked($this->csvFile($rows), ImportKind::Locations, ['code' => 'Code', 'name' => 'Name', 'parent' => 'Inside']);

        $this->assertSame(1, $batch->error_rows);
        $this->assertTrue(ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'too_deep')->exists());
    }

    public function test_custodians_are_matched_by_employee_number_then_e_mail_then_name(): void
    {
        $this->imported($this->uploadedFixture('custodians.csv'), ImportKind::Custodians, ['name' => 'Name', 'employee_number' => 'Employee number', 'email' => 'E-mail']);

        $update = "Name,Employee number,E-mail\nThandi N. Nkosi,E2001,thandi@example.org\nSam Keeper,,sam@example.org\n";
        $batch = $this->imported($this->csvFile($update, 'people.csv'), ImportKind::Custodians, ['name' => 'Name', 'employee_number' => 'Employee number', 'email' => 'E-mail']);

        $this->assertSame([0, 2], [$batch->create_count, $batch->update_count], 'Thandi is matched by number; Sam is matched by name once his number and e-mail are unknown, so he is updated too');
        $this->in(function (): void {
            $this->assertSame('Thandi N. Nkosi', Custodian::query()->where('employee_number', 'E2001')->value('name'));
            $this->assertSame(1, Custodian::query()->where('name', 'Thandi N. Nkosi')->count());
        });
    }

    public function test_cost_centres_need_an_existing_department(): void
    {
        $csv = "Code,Name,Department\nCC9,New centre,FIN\nCC8,Bad centre,NOPE\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::CostCentres, ['code' => 'Code', 'name' => 'Name', 'department' => 'Department']);

        $this->assertSame([1, 1], [$batch->valid_rows, $batch->error_rows]);
    }

    public function test_a_structure_import_can_be_rolled_back_unless_the_rows_are_in_use(): void
    {
        $batch = $this->imported($this->uploadedFixture('locations.csv'), ImportKind::Locations, ['code' => 'Code', 'name' => 'Name', 'parent' => 'Inside']);

        $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $batch, 'Wrong building'));
        $this->assertSame(0, $this->in(fn () => Location::query()->whereIn('code', ['HQ-1F', 'HQ-1F-A'])->count()));

        // Use one of the places, then try again with a fresh import of the same kind.
        $again = $this->imported($this->csvFile("Code,Name,Inside\nHQ-1F,First floor,HQ\n", 'one.csv'), ImportKind::Locations, ['code' => 'Code', 'name' => 'Name', 'parent' => 'Inside']);
        $this->in(function (): void {
            $id = Location::query()->where('code', 'HQ-1F')->value('id');
            app(AssetChanges::class)->createApproved($this->uploader, ['description' => 'Desk', 'asset_number' => 'U-1', 'location_id' => $id], 'test', 'test');
        });

        try {
            $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $again, 'Mistake'));
            $this->fail('the place is in use');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $this->in(fn () => Location::query()->where('code', 'HQ-1F')->count()));
    }

    public function test_a_financial_register_is_kept_as_a_snapshot_and_changes_no_asset(): void
    {
        $this->imported($this->csvFile("Asset number,Description\nFIN-0001,Server\n", 'a.csv'), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description']);

        $batch = $this->imported($this->uploadedFixture('financial.csv'), ImportKind::FinancialRegister,
            ['asset_number' => 'Asset number', 'cost' => 'Cost', 'accumulated_depreciation' => 'Accumulated depreciation', 'carrying_value' => 'Carrying value', 'gl_account' => 'GL account', 'cost_centre' => 'Cost centre', 'disposed' => 'Disposed'],
            ['as_at' => '2025-03-31']);

        $this->assertSame(3, $batch->create_count);
        $this->assertSame(2, ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'not_in_register')->count(), 'two of the three numbers are not in the asset register');

        $this->in(function () use ($batch): void {
            $this->assertSame(3, FinancialRegisterLine::query()->where('batch_id', $batch->id)->count());
            $line = FinancialRegisterLine::query()->where('asset_number', 'FIN-0001')->firstOrFail();
            $this->assertSame(1000000, $line->cost_cents);
            $this->assertSame(750000, $line->carrying_value_cents);
            $this->assertSame('2025-03-31', $line->as_at->toDateString());
            $this->assertTrue(FinancialRegisterLine::query()->where('asset_number', 'FIN-0003')->value('disposed'));
            $this->assertSame(1, Asset::query()->count(), 'the asset register is untouched');
        });

        $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $batch, 'Wrong extract'));
        $this->assertSame(0, $this->in(fn () => FinancialRegisterLine::query()->count()));
    }

    public function test_a_financial_register_needs_a_date_and_not_a_future_one(): void
    {
        $upload = $this->in(fn () => app(ImportRunner::class)->upload($this->uploader, $this->uploadedFixture('financial.csv'), ImportKind::FinancialRegister));

        foreach ([[], ['as_at' => 'soon'], ['as_at' => now()->addYear()->format('Y-m-d')]] as $options) {
            try {
                $this->in(fn () => app(ImportRunner::class)->saveMapping($this->uploader, $upload, ['asset_number' => 'Asset number', 'cost' => 'Cost'], $options));
                $this->fail('an as-at date is required');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('as_at', $e->errors());
            }
        }
    }

    public function test_the_financial_arithmetic_is_checked_and_a_missing_carrying_value_is_worked_out(): void
    {
        $csv = "Asset number,Cost,Accumulated depreciation,Carrying value\nX-1,1000,200,\nX-2,1000,200,900\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::FinancialRegister, ['asset_number' => 'Asset number', 'cost' => 'Cost', 'accumulated_depreciation' => 'Accumulated depreciation', 'carrying_value' => 'Carrying value'], ['as_at' => '2025-03-31']);

        $this->assertSame(0, $batch->error_rows);
        $this->assertTrue(ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'arithmetic')->where('row_number', 3)->exists());
        $this->assertFalse(ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'arithmetic')->where('row_number', 2)->exists());
    }

    public function test_a_cost_centre_update_changes_only_what_the_file_says(): void
    {
        $csv = "Code,Name\nCC1,Head office renamed\n";
        $batch = $this->imported($this->csvFile($csv), ImportKind::CostCentres, ['code' => 'Code', 'name' => 'Name']);

        $this->assertSame(1, $batch->update_count);
        $this->in(function (): void {
            $cc = CostCentre::query()->where('code', 'CC1')->firstOrFail();
            $this->assertSame('Head office renamed', $cc->name);
            $this->assertNotNull($cc->department_id, 'the department column was not in the file, so it is kept');
        });
    }
}
