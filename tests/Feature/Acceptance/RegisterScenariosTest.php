<?php

namespace Tests\Feature\Acceptance;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Import\ImportRunner;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/**
 * UAT scenarios 1 and 2 (docs/uat/ACCEPTANCE.md, spec section 51). Each is a workflow from the point of view of the people doing it, with its acceptance
 * criteria asserted at the end; they use the application's own front door (the web form, the import service) and no shortcuts into the tables.
 */
class RegisterScenariosTest extends TestCase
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

    public function test_scenario_01_create_asset(): void
    {
        $dept = CurrentOrganisation::run($this->team->id, fn () => Department::query()->firstOrFail());

        // An asset manager registers an asset through the form. Acceptance: it is saved with money in cents, waits for a SECOND person, is invisible as
        // "approved" until then, and the register shows it with its history after approval.
        $this->actingAs($this->uploader)->post('/assets', [
            'description' => 'Rack server', 'department_id' => $dept->id, 'acquisition_cost' => '45 000.50', 'current_value' => '40000', 'depreciation_method' => 'straight_line',
            'useful_life_months' => 60, 'status' => 'active', 'condition' => 'new', 'ownership' => 'owned', 'lifecycle' => 'in_service',
        ])->assertRedirect();

        $asset = Asset::query()->forOrganisation($this->team->id)->where('description', 'Rack server')->firstOrFail();
        $this->assertSame(4500050, $asset->acquisition_cost_cents);
        $this->assertTrue($asset->pending_approval);
        $this->assertNotSame('', $asset->asset_number, 'it is numbered automatically');

        $request = $asset->approvals()->forOrganisation($this->team->id)->firstOrFail();
        $this->actingAs($this->uploader)->post('/approvals/'.$request->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertTrue($asset->fresh()->pending_approval, 'the person who created it cannot approve it');

        $this->actingAs($this->approver)->post('/approvals/'.$request->id.'/decide', ['decision' => 'approve', 'note' => 'Invoice seen'])->assertSessionHas('status');
        $this->assertFalse($asset->fresh()->pending_approval);

        $this->actingAs($this->uploader)->get('/assets/'.$asset->id)->assertOk()->assertSee('Rack server')->assertSee('History');
        $actions = CurrentOrganisation::run($this->team->id, fn () => AuditEntry::query()->where('subject_type', 'asset')->where('subject_id', $asset->id)->pluck('action')->all());
        $this->assertContains('asset.created', $actions);
        $this->assertTrue(CurrentOrganisation::run($this->team->id, fn () => app(AuditLog::class)->verify($this->team->id)['ok']), 'the audit trail is intact');
    }

    public function test_scenario_02_import_asset_register(): void
    {
        // Acceptance: a spreadsheet is uploaded, mapped and checked (bad rows reported with their row numbers, good rows kept); a SECOND person approves; the
        // good rows become assets in one step; and the whole batch can be rolled back, leaving the register as it was.
        $runner = app(ImportRunner::class);

        $validRows = count(array_filter(file($this->fixture('assets-valid.csv'), FILE_IGNORE_NEW_LINES), fn ($line) => trim($line) !== '')) - 1;
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $this->assertNotSame('failed', $batch->status->value ?? (string) $batch->status);

        CurrentOrganisation::run($this->team->id, function () use ($runner, $batch, $validRows): void {
            $before = Asset::query()->notArchived()->count();
            $batch = $runner->submit($this->uploader, $batch->refresh());
            $this->assertSame(0, Asset::query()->notArchived()->count() - $before, 'nothing is imported before it is approved');

            try {
                $runner->decide($this->uploader, $batch->refresh(), true);
                $this->fail('the person who submitted an import cannot approve it');
            } catch (ApprovalRefused $e) {
                $this->assertSame('You cannot approve or reject your own import. Someone else has to decide it.', $e->getMessage());
            }

            $this->assertSame(ImportStatus::AwaitingApproval, $batch->refresh()->status, 'the refused attempt changed nothing');

            $runner->decide($this->approver, $batch->refresh(), true, 'Reviewed');
            $applied = ImportBatch::query()->findOrFail($batch->getKey());
            $imported = Asset::query()->notArchived()->count() - $before;
            $this->assertGreaterThan(0, $imported, 'approved rows become assets');
            $this->assertSame($validRows, $imported, 'every good row of the file, and only those, became an asset');

            $runner->rollback($this->approver, $applied->refresh(), 'Wrong period');
            $this->assertSame($before, Asset::query()->notArchived()->count(), 'a rollback withdraws exactly what the import added (its history stays)');
        });
    }
}
