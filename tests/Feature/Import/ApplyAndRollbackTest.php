<?php

namespace Tests\Feature\Import;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\ImportBatch;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Audit\AuditLog;
use App\Services\Import\ImportRunner;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** An import goes in whole or not at all, and an applied import can be undone only when nothing has touched what it did. */
class ApplyAndRollbackTest extends TestCase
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

    public function test_a_failure_part_way_through_leaves_nothing_behind(): void
    {
        $failing = new class(app(AuditLog::class)) extends AssetChanges
        {
            public int $created = 0;

            public function createApproved(User $actor, array $input, string $source, string $reason): Asset
            {
                if (++$this->created === 3) {
                    throw new RuntimeException('the disk is full');
                }

                return parent::createApproved($actor, $input, $source, $reason);
            }
        };
        $this->app->instance(AssetChanges::class, $failing);

        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->assertSame(ImportStatus::Failed, $batch->status);
        $this->assertStringContainsString('Nothing was imported', (string) $batch->message);
        $this->assertSame(0, $this->in(fn () => Asset::query()->count()));
        $this->assertSame(0, DB::table('asset_changes')->count());
        $this->assertSame(0, DB::table('import_effects')->count());
        $this->assertSame(0, DB::table('audit_entries')->where('action', 'asset.imported')->count(), 'the rows written before the failure went with the transaction');
        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'import.failed')->count());

        // The reasons are in the open and the file can be tried again.
        $this->assertNull($batch->batch_key);
        $this->app->forgetInstance(AssetChanges::class);
        $retry = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $this->assertSame(ImportStatus::Applied, $retry->status);
        $this->assertSame(3, $this->in(fn () => Asset::query()->count()));
    }

    public function test_a_register_that_changed_after_the_check_stops_the_import_whole(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $this->in(fn () => app(ImportRunner::class)->submit($this->uploader, $batch));

        // Between the check and the approval somebody registers one of the numbers.
        $this->in(fn () => app(AssetChanges::class)->create($this->uploader, ['description' => 'Squatter', 'asset_number' => 'IMP-0003']));

        $this->in(fn () => app(ImportRunner::class)->decide($this->approver, $batch->refresh(), true));

        $batch->refresh();
        $this->assertSame(ImportStatus::Failed, $batch->status);
        $this->assertStringContainsString('Row 4', (string) $batch->message);
        $this->assertSame(1, $this->in(fn () => Asset::query()->count()), 'only the squatter exists');
    }

    public function test_a_rollback_removes_what_was_created_and_the_file_can_come_in_again(): void
    {
        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $batch, 'Wrong period'));

        $batch->refresh();
        $this->assertSame(ImportStatus::RolledBack, $batch->status);
        $this->assertSame(0, $this->in(fn () => Asset::query()->notArchived()->count()), 'the register is as it was');
        $this->assertSame(3, $this->in(fn () => Asset::query()->whereNotNull('archived_at')->count()), 'what was created is withdrawn, not erased: its history stays');
        $this->assertSame(0, $this->in(fn () => Asset::query()->where('asset_number', 'IMP-0001')->count()), 'its number is free again');
        $this->assertSame(3, DB::table('audit_entries')->where('action', 'asset.import_withdrawn')->count());
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'import.rolled_back')->count());
        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok'], 'the trail keeps the whole story and still verifies');

        $again = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $this->assertSame(ImportStatus::Applied, $again->status);
        $this->assertNotSame($batch->id, $again->id);
        $this->assertSame(3, $this->in(fn () => Asset::query()->notArchived()->count()));
    }

    public function test_a_rollback_is_refused_while_the_asset_has_open_work(): void
    {
        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $asset = $this->in(fn () => Asset::query()->where('asset_number', 'IMP-0001')->firstOrFail());
        $run = fn () => $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $batch->fresh(), 'Wrong period'));

        // An open work order on one of the imported assets.
        $orderId = DB::table('work_orders')->insertGetId([
            'organisation_id' => $this->team->id, 'reference' => 'WO-000001', 'asset_id' => $asset->id, 'title' => 'Service it', 'status' => WorkOrder::OPEN,
            'due_on' => now()->addDays(5)->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $run();
            $this->fail('the rollback should have been refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('has an open work order', implode(' ', $e->errors()['rollback']));
        }

        $this->assertSame(ImportStatus::Applied, $batch->fresh()->status);
        $this->assertSame(0, $this->in(fn () => Asset::query()->whereNotNull('archived_at')->count()), 'nothing was withdrawn');

        // Once the work is finished the same rollback goes through.
        DB::table('work_orders')->where('id', $orderId)->update(['status' => 'completed']);
        $run();
        $this->assertSame(ImportStatus::RolledBack, $batch->fresh()->status);
    }

    public function test_a_rollback_puts_updated_values_back(): void
    {
        $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $update = "Asset number,Description,Acquisition cost,Custodian\nIMP-0001,Laptop 14 inch,16 500.00,E1002\n";
        $batch = $this->imported($this->csvFile($update, 'update.csv'), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description', 'acquisition_cost' => 'Acquisition cost', 'custodian' => 'Custodian']);
        $this->assertSame(1, $batch->update_count);

        $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $batch, 'Not the final figures'));

        $this->in(function (): void {
            $laptop = Asset::query()->where('asset_number', 'IMP-0001')->firstOrFail();
            $this->assertSame(1599900, $laptop->acquisition_cost_cents);
            $this->assertSame('E1001', $laptop->custodian->employee_number);
            $this->assertTrue(AssetChange::query()->where('asset_id', $laptop->id)->where('source', 'like', 'rollback:%')->exists());
        });
    }

    public function test_a_rollback_is_refused_when_anything_changed_since(): void
    {
        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->in(function (): void {
            $asset = Asset::query()->where('asset_number', 'IMP-0002')->firstOrFail();
            app(AssetChanges::class)->update($this->uploader, $asset, ['notes' => 'Moved the shelf'], null);
        });

        try {
            $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $batch, 'Mistake'));
            $this->fail('the rollback should be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('IMP-0002', implode(' ', $e->errors()['rollback']));
        }

        $this->assertSame(ImportStatus::Applied, $batch->refresh()->status);
        $this->assertSame(3, $this->in(fn () => Asset::query()->count()), 'nothing at all was removed');
    }

    public function test_a_rollback_needs_a_reason_and_an_applied_batch(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        foreach ([[$batch, 'because'], [$this->imported($this->csvFile("Asset number,Description\nRB-1,Thing\n"), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description']), '']] as [$target, $reason]) {
            try {
                $this->in(fn () => app(ImportRunner::class)->rollback($this->approver, $target, $reason));
                $this->fail('the rollback should be refused');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_cancelling_releases_the_file_and_deletes_it(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $path = app(ImportRunner::class)->absolute($batch);
        $this->assertFileExists($path);

        $this->in(fn () => app(ImportRunner::class)->cancel($this->uploader, $batch));

        $this->assertSame(ImportStatus::Cancelled, $batch->refresh()->status);
        $this->assertFileDoesNotExist($path);
        $this->assertNull($batch->batch_key);
    }

    public function test_the_stored_file_lives_on_the_private_disk_under_the_organisation(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->assertStringStartsWith('imports/'.$this->team->id.'/', $batch->stored_path);
        $this->assertStringContainsString('storage/app/private', app(ImportRunner::class)->absolute($batch));
        $this->assertNotSame(1, preg_match('/valid/', $batch->stored_path), 'the stored name is not the uploaded one');
        $this->assertSame(hash_file('sha256', $this->fixture('assets-valid.csv')), $batch->file_hash);
        $this->assertInstanceOf(ImportBatch::class, $batch);
    }
}
