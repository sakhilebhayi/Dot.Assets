<?php

namespace Tests\Feature\Import;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\ImportIssue;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Import\ImportRunner;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** The asset-register import from upload to applied: what the check reports, who may decide, and what lands in the register and the audit chain. */
class AssetImportTest extends TestCase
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

    /** @return array<string, string> */
    private function errorsMapping(): array
    {
        return ['asset_number' => 'Asset number', 'description' => 'Description', 'serial_number' => 'Serial number', 'category' => 'Category', 'department' => 'Department',
            'cost_centre' => 'Cost centre', 'location' => 'Location', 'acquisition_date' => 'Acquisition date', 'acquisition_cost' => 'Acquisition cost', 'barcode' => 'Barcode'];
    }

    private function in(callable $callback): mixed
    {
        return CurrentOrganisation::run($this->team->id, $callback);
    }

    public function test_a_clean_file_is_checked_approved_by_someone_else_and_imported(): void
    {
        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->assertSame(ImportStatus::Applied, $batch->status);
        $this->assertSame([3, 3, 0, 3, 0], [$batch->total_rows, $batch->valid_rows, $batch->error_rows, $batch->create_count, $batch->update_count]);

        $this->in(function () use ($batch): void {
            $laptop = Asset::query()->where('asset_number', 'IMP-0001')->firstOrFail();

            $this->assertSame(1599900, $laptop->acquisition_cost_cents);
            $this->assertSame('2025-03-31', $laptop->acquisition_date->toDateString());
            $this->assertSame('Finance', $laptop->department->name);
            $this->assertSame('E1001', $laptop->custodian->employee_number);
            $this->assertFalse($laptop->pending_approval, 'the batch approval stands for the per-asset one');
            $this->assertSame('in_service', $laptop->lifecycle->value);
            $this->assertSame(825050, Asset::query()->where('asset_number', 'IMP-0003')->value('acquisition_cost_cents'));

            $history = AssetChange::query()->where('asset_id', $laptop->id)->get();
            $this->assertTrue($history->every(fn ($c) => $c->source === 'import:'.$batch->id && $c->approval_status === 'approved'));
            $this->assertNotEmpty($history->firstWhere('field', 'acquisition_cost_cents'));
        });

        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
        $this->assertSame(3, DB::table('audit_entries')->where('chain', $this->team->id)->where('action', 'asset.imported')->count());
        $this->assertSame(1, DB::table('audit_entries')->where('chain', $this->team->id)->where('action', 'import.applied')->count());
    }

    public function test_the_report_lists_every_kind_of_problem_with_its_row(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-errors.csv'), ImportKind::AssetRegister, $this->errorsMapping());

        $this->assertSame(ImportStatus::Validated, $batch->status);
        $this->assertSame(9, $batch->total_rows);
        $this->assertSame(8, $batch->error_rows);
        $this->assertSame(1, $batch->valid_rows);
        $this->assertGreaterThanOrEqual(2, $batch->duplicate_rows);

        $codes = ImportIssue::query()->where('batch_id', $batch->id)->where('severity', 'error')->get()->groupBy('row_number')->map(fn ($g) => $g->pluck('code')->all());

        $this->assertContains('duplicate_in_file', $codes[3]);
        $this->assertContains('unknown_reference', $codes[4]);
        $this->assertContains('bad_date', $codes[5]);
        $this->assertContains('bad_amount', $codes[6]);
        $this->assertContains('missing_description', $codes[7]);
        $this->assertContains('duplicate_in_file', $codes[8], 'the same barcode twice');
        $this->assertContains('bad_amount', $codes[9], 'a negative cost');
        $this->assertContains('future_date', $codes[10]);
    }

    public function test_a_file_with_errors_cannot_be_sent_for_approval(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-errors.csv'), ImportKind::AssetRegister, $this->errorsMapping());

        try {
            $this->in(fn () => app(ImportRunner::class)->submit($this->uploader, $batch));
            $this->fail('submit should be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('all rows or none', $e->errors()['submit'][0]);
        }

        $this->assertSame(0, $this->in(fn () => Asset::query()->count()));
    }

    public function test_the_person_who_uploaded_cannot_approve_their_own_import(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $this->in(fn () => app(ImportRunner::class)->submit($this->uploader, $batch));

        $this->expectException(ApprovalRefused::class);
        $this->in(fn () => app(ImportRunner::class)->decide($this->uploader, $batch->refresh(), true));
    }

    public function test_a_rejection_needs_a_reason_and_imports_nothing(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $this->in(fn () => app(ImportRunner::class)->submit($this->uploader, $batch));

        try {
            $this->in(fn () => app(ImportRunner::class)->decide($this->approver, $batch->refresh(), false, ''));
            $this->fail('a reason is required');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->in(fn () => app(ImportRunner::class)->decide($this->approver, $batch->refresh(), false, 'Wrong period'));

        $this->assertSame(ImportStatus::Rejected, $batch->refresh()->status);
        $this->assertSame(0, $this->in(fn () => Asset::query()->count()));
        $this->assertNull($batch->batch_key, 'a rejected file can be tried again once corrected');
    }

    public function test_the_same_file_is_the_same_batch_and_is_applied_once(): void
    {
        $first = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $again = $this->in(fn () => app(ImportRunner::class)->upload($this->uploader, $this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister));
        $this->assertTrue($first->is($again));
        $this->assertFalse($again->wasRecentlyCreated);

        // A repeated apply (a retry, a double delivery) finds nothing to claim.
        $this->in(fn () => app(ImportRunner::class)->apply($first->refresh()));
        $this->assertSame(3, $this->in(fn () => Asset::query()->count()));
        $this->assertSame(1, ImportBatch::query()->forOrganisation($this->team->id)->count());
    }

    public function test_known_numbers_are_updated_blank_cells_clear_nothing_and_unmapped_columns_are_left_alone(): void
    {
        $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $update = "Asset number,Description,Acquisition cost,Serial number,Custodian\nIMP-0001,Laptop 14 inch,16 500.00,,E1002\nIMP-0002,Office desk,4500,,\n";
        $mapping = ['asset_number' => 'Asset number', 'description' => 'Description', 'acquisition_cost' => 'Acquisition cost', 'serial_number' => 'Serial number', 'custodian' => 'Custodian'];
        $batch = $this->imported($this->csvFile($update, 'update.csv'), ImportKind::AssetRegister, $mapping);

        $this->assertSame([0, 1, 1], [$batch->create_count, $batch->update_count, $batch->unchanged_count]);

        $this->in(function () use ($batch): void {
            $laptop = Asset::query()->where('asset_number', 'IMP-0001')->firstOrFail();

            $this->assertSame(1650000, $laptop->acquisition_cost_cents);
            $this->assertSame('E1002', $laptop->custodian->employee_number);
            $this->assertSame('SN-1001', $laptop->serial_number, 'a blank cell never clears a value');
            $this->assertSame('Finance', $laptop->department->name, 'an unmapped column is not touched');
            $this->assertSame('E1001', $laptop->previousCustodian->employee_number);

            $changed = AssetChange::query()->where('asset_id', $laptop->id)->where('source', 'import:'.$batch->id)->pluck('field')->all();
            $this->assertEqualsCanonicalizing(['acquisition_cost_cents', 'custodian_id'], $changed);
        });
    }

    public function test_create_only_refuses_a_number_that_is_already_there(): void
    {
        $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        // The identical file would be the same (applied) batch, so use a copy with one more row.
        $copy = $this->csvFile(file_get_contents($this->fixture('assets-valid.csv'))."IMP-0004,New thing,,IT,FIN,CC1,HQ,E1001,01/01/2025,100,100,good\n", 'again.csv');
        $batch = $this->checked($copy, ImportKind::AssetRegister, $this->validMapping(), ['mode' => 'create_only']);

        $this->assertSame(3, $batch->error_rows);
        $this->assertSame(1, $batch->create_count);
        $this->assertTrue(ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'already_exists')->exists());
    }

    public function test_a_number_barcode_or_serial_in_the_register_is_caught(): void
    {
        $this->in(fn () => app(AssetChanges::class)->create($this->uploader, ['description' => 'Existing', 'asset_number' => 'OLD-1', 'barcode' => 'BC-1', 'serial_number' => 'SER-1']));

        $csv = "Asset number,Description,Barcode,Serial number\nNEW-1,Thing,BC-1,SER-1\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description', 'barcode' => 'Barcode', 'serial_number' => 'Serial number']);

        $codes = ImportIssue::query()->where('batch_id', $batch->id)->pluck('severity', 'code')->all();

        $this->assertSame('error', $codes['duplicate_in_register']);
        $this->assertSame('warning', $codes['duplicate_serial']);
    }

    public function test_an_archived_or_disposed_asset_cannot_be_updated_by_import(): void
    {
        $asset = $this->in(fn () => app(AssetChanges::class)->create($this->uploader, ['description' => 'Old', 'asset_number' => 'ARC-1']));

        $batch = $this->checked($this->csvFile("Asset number,Description\nARC-1,Renamed\n"), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description']);

        $this->assertSame(1, $batch->error_rows, 'still waiting for its first approval');
        $this->assertTrue(ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'not_editable')->exists());
        $this->assertSame('Old', $this->in(fn () => $asset->fresh()->description));
    }

    public function test_an_archived_department_or_ambiguous_name_is_not_accepted(): void
    {
        $this->in(function (): void {
            Department::query()->where('code', 'OPS')->update(['archived_at' => now()]);
            Department::query()->create(['code' => 'TW1', 'name' => 'Twin']);
            Department::query()->create(['code' => 'TW2', 'name' => 'Twin']);
        });

        $csv = "Asset number,Description,Department\nA-1,One,OPS\nA-2,Two,Twin\nA-3,Three,twin\nA-4,Four,TW1\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description', 'department' => 'Department']);

        $codes = ImportIssue::query()->where('batch_id', $batch->id)->pluck('code', 'row_number')->all();

        $this->assertSame('archived_reference', $codes[2]);
        $this->assertSame('ambiguous_reference', $codes[3]);
        $this->assertSame('ambiguous_reference', $codes[4]);
        $this->assertArrayNotHasKey(5, $codes);
    }

    public function test_a_cost_centre_in_another_department_is_a_warning_not_an_error(): void
    {
        $csv = "Asset number,Description,Department,Cost centre\nA-1,One,OPS,CC1\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description', 'department' => 'Department', 'cost_centre' => 'Cost centre']);

        $this->assertSame(0, $batch->error_rows);
        $this->assertSame(1, $batch->warning_rows);
        $this->assertTrue(ImportIssue::query()->where('batch_id', $batch->id)->where('code', 'conflicting_values')->exists());
    }

    public function test_the_mapping_must_be_whole_and_a_column_cannot_be_used_twice(): void
    {
        $batch = $this->in(fn () => app(ImportRunner::class)->upload($this->uploader, $this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister));

        foreach ([['description' => 'Description'], ['asset_number' => 'Asset number', 'description' => 'Asset number'], ['asset_number' => 'Nope', 'description' => 'Description']] as $mapping) {
            try {
                $this->in(fn () => app(ImportRunner::class)->saveMapping($this->uploader, $batch, $mapping, []));
                $this->fail('a bad mapping should be refused');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_step_is_on_the_audit_trail(): void
    {
        $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $actions = DB::table('audit_entries')->where('chain', $this->team->id)->where('action', 'like', 'import.%')->orderBy('id')->pluck('action')->all();

        $this->assertSame(['import.uploaded', 'import.mapped', 'import.validated', 'import.submitted', 'import.approved', 'import.applied'], $actions);
    }
}
