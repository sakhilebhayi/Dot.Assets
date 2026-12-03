<?php

namespace Tests\Feature\Import;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** The import pages: who may open and use them, the whole flow through forms, the downloads, and that one company never sees another's batch. */
class ImportHttpTest extends TestCase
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

    public function test_only_the_right_roles_reach_each_page(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $reader = $this->member($this->team, Role::ReadOnly);
        $auditor = $this->member($this->team, Role::Auditor);
        $department = CurrentOrganisation::run($this->team->id, fn () => Department::query()->where('code', 'FIN')->value('id'));
        $manager = $this->member($this->team, Role::DepartmentManager, $department);

        $this->actingAs($reader)->get('/imports')->assertForbidden();
        $this->actingAs($reader)->get('/quality')->assertForbidden();
        $this->actingAs($manager)->get('/imports')->assertForbidden();
        $this->actingAs($manager)->get('/quality')->assertForbidden();

        $this->actingAs($auditor)->get('/imports')->assertOk();
        $this->actingAs($auditor)->get('/imports/'.$batch->id)->assertOk()->assertSee('assets-valid.csv');
        $this->actingAs($auditor)->get('/quality')->assertOk();
        $this->actingAs($auditor)->get('/imports/new')->assertForbidden();
        $this->actingAs($auditor)->post('/imports/'.$batch->id.'/validate')->assertForbidden();
        $this->actingAs($auditor)->post('/imports/'.$batch->id.'/decide', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($auditor)->post('/imports/'.$batch->id.'/rollback', ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->approver)->post('/imports/'.$batch->id.'/rollback', ['reason' => 'x'])->assertForbidden();

        $this->actingAs($this->approver)->get('/imports/new')->assertForbidden();
    }

    public function test_the_whole_flow_through_the_forms(): void
    {
        $this->actingAs($this->uploader)->get('/imports/new')->assertOk()->assertSee('Upload and map the columns');

        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'asset_register', 'file' => $this->uploadedFixture('assets-valid.csv')])->assertRedirect();
        $batch = ImportBatch::query()->forOrganisation($this->team->id)->firstOrFail();

        $this->actingAs($this->uploader)->get('/imports/'.$batch->id.'/mapping')->assertOk()->assertSee('Asset number')->assertSee('Save and check the file');
        $this->actingAs($this->uploader)->post('/imports/'.$batch->id.'/mapping', ['mapping' => $this->validMapping(), 'mode' => 'create_or_update', 'lifecycle' => 'in_service', 'check' => 1])
            ->assertRedirect('/imports/'.$batch->id);

        $this->assertSame(ImportStatus::Validated, $batch->refresh()->status);
        $this->actingAs($this->uploader)->get('/imports/'.$batch->id)->assertOk()->assertSee('Send for approval')->assertSee('Nothing to report');

        $this->actingAs($this->uploader)->post('/imports/'.$batch->id.'/submit')->assertRedirect();
        $this->assertSame(ImportStatus::AwaitingApproval, $batch->refresh()->status);

        // The uploader cannot decide; the page does not even offer it to them, and the attempt is refused.
        $this->actingAs($this->uploader)->get('/imports/'.$batch->id)->assertOk()->assertDontSee('Approve and import');
        $this->actingAs($this->approver)->get('/imports/'.$batch->id)->assertOk()->assertSee('Approve and import');

        $this->actingAs($this->approver)->post('/imports/'.$batch->id.'/decide', ['decision' => 'reject'])->assertSessionHasErrors('note');
        $this->actingAs($this->approver)->post('/imports/'.$batch->id.'/decide', ['decision' => 'approve'])->assertRedirect('/imports/'.$batch->id);

        $this->assertSame(ImportStatus::Applied, $batch->refresh()->status);
        $this->assertSame(3, CurrentOrganisation::run($this->team->id, fn () => Asset::query()->count()));
        $this->actingAs($this->approver)->get('/imports/'.$batch->id)->assertOk()->assertSee('Imported')->assertDontSee('Roll back this import');
        $this->actingAs($this->admin)->get('/imports/'.$batch->id)->assertOk()->assertSee('Roll back this import');
        $this->actingAs($this->approver)->get('/imports')->assertOk()->assertSee('assets-valid.csv');

        // A repeat of the decision is refused: it was already made.
        $this->actingAs($this->approver)->post('/imports/'.$batch->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('decision');
    }

    public function test_the_uploader_cannot_approve_their_own_batch_even_with_the_right_role(): void
    {
        $both = $this->member($this->team, Role::SystemAdministrator);
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        $batch->forceFill(['uploaded_by' => $both->id])->save();
        $this->actingAs($both)->post('/imports/'.$batch->id.'/submit')->assertRedirect();

        $this->actingAs($both)->post('/imports/'.$batch->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertSame(ImportStatus::AwaitingApproval, $batch->refresh()->status);
    }

    public function test_a_bad_upload_is_refused_with_a_plain_reason(): void
    {
        $exe = $this->csvFile("MZ\x90\x00 program", 'register.csv');
        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'asset_register', 'file' => $exe])->assertSessionHasErrors('file');

        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'asset_register'])->assertSessionHasErrors('file');
        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'nonsense', 'file' => $this->uploadedFixture('assets-valid.csv')])->assertSessionHasErrors('kind');

        $this->assertSame(0, ImportBatch::query()->forOrganisation($this->team->id)->count());
    }

    public function test_the_same_file_uploaded_twice_goes_to_the_batch_that_is_there(): void
    {
        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'asset_register', 'file' => $this->uploadedFixture('assets-valid.csv')]);
        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'asset_register', 'file' => $this->uploadedFixture('assets-valid.csv')])->assertRedirect()->assertSessionHas('status', 'This file was already uploaded. Here it is.');

        $this->assertSame(1, ImportBatch::query()->forOrganisation($this->team->id)->count());
    }

    public function test_a_batch_of_another_company_is_a_404_everywhere(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        [$other, $otherOwner] = $this->company('Other Ltd');
        $this->actingAs($otherOwner)->get('/imports')->assertOk()->assertDontSee('assets-valid.csv');

        foreach (['get' => ['', '/status', '/report', '/mapping'], 'post' => ['/validate', '/submit', '/cancel', '/decide', '/rollback']] as $method => $paths) {
            foreach ($paths as $path) {
                $this->actingAs($otherOwner)->{$method}('/imports/'.$batch->id.$path, $method === 'post' ? ['decision' => 'approve', 'reason' => 'x'] : [])->assertNotFound();
            }
        }

        $this->assertNotNull($other);
    }

    public function test_the_report_downloads_as_csv_and_defuses_spreadsheet_formulas(): void
    {
        $csv = "Asset number,Description,Location\nA-1,One,=HYPERLINK(\"http://example.test\")\n";
        $batch = $this->checked($this->csvFile($csv), ImportKind::AssetRegister, ['asset_number' => 'Asset number', 'description' => 'Description', 'location' => 'Location']);

        $response = $this->actingAs($this->approver)->get('/imports/'.$batch->id.'/report')->assertOk();
        $body = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringNotContainsString(',=HYPERLINK', $body);
        $this->assertStringContainsString('Row,Severity,Column,Problem', $body);
    }

    public function test_every_kind_has_a_template_with_its_columns(): void
    {
        foreach (ImportKind::cases() as $kind) {
            $body = $this->actingAs($this->uploader)->get('/imports/template/'.$kind->value)->assertOk()->streamedContent();

            $this->assertStringContainsString("\n", $body);
        }

        $this->assertStringContainsString('Asset number', $this->actingAs($this->uploader)->get('/imports/template/asset_register')->streamedContent());
        $this->actingAs($this->uploader)->get('/imports/template/nonsense')->assertNotFound();
    }

    public function test_the_status_page_answers_json_for_the_poll(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->actingAs($this->approver)->getJson('/imports/'.$batch->id.'/status')->assertOk()->assertJson(['status' => 'validated', 'busy' => false, 'total' => 3]);
    }

    public function test_rolling_back_through_the_page_needs_a_reason(): void
    {
        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());

        $this->actingAs($this->admin)->post('/imports/'.$batch->id.'/rollback', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post('/imports/'.$batch->id.'/rollback', ['reason' => 'Wrong period'])->assertRedirect();

        $this->assertSame(ImportStatus::RolledBack, $batch->refresh()->status);
    }

    public function test_a_failed_rollback_shows_why_on_the_page(): void
    {
        $batch = $this->imported($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        CurrentOrganisation::run($this->team->id, fn () => app(AssetChanges::class)->update($this->uploader, Asset::query()->where('asset_number', 'IMP-0002')->firstOrFail(), ['notes' => 'moved'], null));

        $this->actingAs($this->admin)->followingRedirects()->post('/imports/'.$batch->id.'/rollback', ['reason' => 'Mistake'])->assertOk()->assertSee('It cannot be rolled back')->assertSee('IMP-0002');
    }
}
