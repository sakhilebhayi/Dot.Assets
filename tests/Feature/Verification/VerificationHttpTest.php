<?php

namespace Tests\Feature\Verification;

use App\Enums\Role;
use App\Enums\VerificationStatus;
use App\Models\Asset;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/** The pages and endpoints: who may open what, the whole flow through the forms, the station's own endpoints, and that one company never reaches another's project. */
class VerificationHttpTest extends TestCase
{
    use BuildsVerification;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVerification();
    }

    protected function tearDown(): void
    {
        $this->tearDownVerification();
        parent::tearDown();
    }

    public function test_a_verifier_sees_only_the_projects_they_are_named_on(): void
    {
        $mine = $this->project(['name' => 'Mine to scan'], verifiers: [$this->verifier->id]);
        $theirs = $this->project(['name' => 'Someone elses count'], verifiers: [$this->otherVerifier->id]);

        $this->actingAs($this->verifier)->get('/verification')->assertOk()->assertSee('Mine to scan')->assertDontSee('Someone elses count');
        $this->actingAs($this->verifier)->get('/verification/'.$mine->id)->assertOk();
        $this->actingAs($this->verifier)->get('/verification/'.$theirs->id)->assertForbidden();
        $this->actingAs($this->verifier)->get('/verification/'.$theirs->id.'/station')->assertForbidden();
        $this->actingAs($this->manager)->get('/verification')->assertOk()->assertSee('Mine to scan')->assertSee('Someone elses count');
    }

    public function test_who_may_open_the_management_pages(): void
    {
        $project = $this->project();

        $this->actingAs($this->verifier)->get('/verification/new')->assertForbidden();
        $this->actingAs($this->verifier)->post('/verification/'.$project->id.'/close')->assertForbidden();
        $this->actingAs($this->verifier)->get('/verification/'.$project->id.'/report')->assertForbidden();
        $this->actingAs($this->verifier)->post('/verification/'.$project->id.'/review')->assertForbidden();
        $this->actingAs($this->manager)->get('/verification/new')->assertOk();
        $this->actingAs($this->manager)->get('/verification/'.$project->id.'/station')->assertForbidden();
        $auditor = $this->member($this->team, Role::Auditor);
        $this->actingAs($auditor)->get('/verification/'.$project->id.'/report')->assertOk();
        $this->actingAs($auditor)->get('/verification/new')->assertForbidden();
    }

    public function test_the_whole_flow_through_the_forms(): void
    {
        $this->actingAs($this->manager)->post('/verification', [
            'name' => 'Floor count', 'period_start' => '2026-12-01', 'period_end' => '2026-12-20', 'department_id' => $this->structure['department']->id,
        ])->assertRedirect();
        $project = VerificationProject::query()->forOrganisation($this->team->id)->firstOrFail();
        $this->assertSame(VerificationStatus::Draft, $project->status);

        $this->actingAs($this->manager)->get('/verification/'.$project->id)->assertOk()->assertSee('Floor count')->assertSee('Start the project');
        $this->actingAs($this->manager)->post('/verification/'.$project->id.'/activate')->assertSessionHasErrors('project');

        $this->actingAs($this->manager)->post('/verification/'.$project->id.'/verifiers', ['verifiers' => [$this->supervisor->id]])->assertSessionHasErrors('verifiers');
        $this->actingAs($this->manager)->post('/verification/'.$project->id.'/verifiers', ['verifiers' => [$this->verifier->id]])->assertSessionHas('status');
        $this->actingAs($this->manager)->put('/verification/'.$project->id, ['name' => 'Floor count 2', 'period_start' => '2026-12-01', 'period_end' => '2026-12-21'])->assertRedirect('/verification/'.$project->id);
        $this->actingAs($this->manager)->post('/verification/'.$project->id.'/activate')->assertSessionHas('status');

        $this->actingAs($this->verifier)->get('/verification/'.$project->id.'/station')->assertOk()->assertSee('data-station', false)->assertSee('Download the list');

        $this->actingAs($this->verifier)->postJson('/verification/sync', ['device' => 'dev-1', 'items' => [$this->scan($project, $this->assets[0]->barcode)]])
            ->assertOk()->assertJsonPath('results.0.status', 'recorded');

        $this->actingAs($this->manager)->post('/verification/'.$project->id.'/close')->assertSessionHas('status');
        $this->actingAs($this->manager)->get('/verification/'.$project->id.'?state=open')->assertOk()->assertSee('Never scanned');

        $open = CurrentOrganisation::run($this->team->id, fn () => VerificationDiscrepancy::query()->where('project_id', $project->id)->get());

        foreach ($open as $d) {
            $this->actingAs($this->supervisor)->post('/verification/discrepancies/'.$d->id.'/decide', ['decision' => 'resolve', 'note' => 'Checked by hand'])->assertSessionHasNoErrors()->assertSessionHas('status');
        }

        $this->actingAs($this->manager)->post('/verification/'.$project->id.'/review')->assertSessionHasErrors('review');
        $this->actingAs($this->supervisor)->post('/verification/'.$project->id.'/review', ['note' => 'Signed off'])->assertSessionHas('status');
        $this->actingAs($this->supervisor)->get('/verification/'.$project->id)->assertOk()->assertSee('Results approved');
        $this->actingAs($this->supervisor)->get('/verification/'.$project->id.'/report')->assertOk()->assertSee('Close-out report')->assertSee('Approved');
    }

    public function test_the_station_page_carries_what_the_script_needs_and_allows_the_camera_for_this_origin_only(): void
    {
        $project = $this->project();

        $page = $this->actingAs($this->verifier)->get('/verification/'.$project->id.'/station');

        $page->assertOk()->assertSee('data-sync-url="'.route('verification.sync').'"', false)->assertSee('data-manifest-url="'.route('verification.manifest', $project).'"', false);
        $this->assertStringContainsString('camera=(self)', (string) $page->headers->get('Permissions-Policy'));
        $this->assertStringContainsString("script-src 'self'", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<script>', $page->getContent());
    }

    public function test_the_manifest_lists_what_is_in_scope_and_pages(): void
    {
        $project = $this->project();
        CurrentOrganisation::run($this->team->id, fn () => Asset::query()->whereKey($this->assets[3]->id)->update(['archived_at' => now()]));

        $first = $this->actingAs($this->verifier)->getJson('/verification/'.$project->id.'/manifest')->assertOk();
        $first->assertJsonCount(3, 'assets')->assertJsonPath('total', 3)->assertJsonPath('next', null)->assertJsonStructure(['assets' => [['id', 'n', 'b', 'r', 'd', 'l', 'c', 'k', 'p']], 'custodians', 'locations']);
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));

        $afterOne = $this->actingAs($this->verifier)->getJson('/verification/'.$project->id.'/manifest?after='.$this->assets[0]->id)->assertOk();
        $afterOne->assertJsonCount(2, 'assets')->assertJsonMissingPath('custodians');

        $this->actingAs($this->otherVerifier)->getJson('/verification/'.$this->project(verifiers: [$this->verifier->id])->id.'/manifest')->assertForbidden();
    }

    public function test_the_sync_endpoint_validates_its_body_and_answers_per_item(): void
    {
        $project = $this->project();

        $this->actingAs($this->verifier)->postJson('/verification/sync', [])->assertStatus(422);
        $this->actingAs($this->verifier)->postJson('/verification/sync', ['device' => 'd', 'items' => []])->assertStatus(422);
        $this->actingAs($this->manager)->postJson('/verification/sync', ['device' => 'd', 'items' => [$this->scan($project, 'X')]])->assertForbidden();

        $res = $this->actingAs($this->verifier)->postJson('/verification/sync', ['device' => 'd', 'items' => [$this->scan($project, $this->assets[0]->barcode), ['key' => 'bad']]])->assertOk();
        $this->assertSame(['recorded', 'rejected'], array_column($res->json('results'), 'status'));
    }

    public function test_the_close_out_csv_defuses_formulas_and_is_audited(): void
    {
        $project = $this->project();
        CurrentOrganisation::run($this->team->id, fn () => Asset::query()->whereKey($this->assets[0]->id)->update(['description' => '=HYPERLINK("http://evil.example","x")']));
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);

        $csv = $this->actingAs($this->manager)->get('/verification/'.$project->id.'/report.csv')->assertOk();
        $body = $csv->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringNotContainsString(',=HYPERLINK', $body);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertSame(1, DB::table('audit_entries')->where('chain', $this->team->id)->where('action', 'verification.report.exported')->count());
    }

    public function test_one_company_cannot_reach_anothers_project(): void
    {
        $project = $this->project();
        [$rival] = $this->company('Rival Ltd');
        $rivalManager = $this->member($rival, Role::AssetManager);

        $this->actingAs($rivalManager)->get('/verification/'.$project->id)->assertNotFound();
        $this->actingAs($rivalManager)->get('/verification/'.$project->id.'/report')->assertNotFound();
        $this->actingAs($rivalManager)->post('/verification/'.$project->id.'/close')->assertNotFound();
        $this->actingAs($rivalManager)->get('/verification')->assertOk()->assertDontSee('Year-end count');
    }

    public function test_a_person_with_no_role_is_turned_away(): void
    {
        $noRole = $this->member($this->team, Role::ServiceDesk);

        $this->actingAs($noRole)->get('/verification')->assertForbidden();
    }

    public function test_the_records_page_shows_a_verifier_only_their_own_scans(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);
        $this->send($this->otherVerifier, [$this->scan($project, $this->assets[1]->barcode)]);

        $this->actingAs($this->verifier)->get('/verification/'.$project->id)->assertOk()->assertSee($this->assets[0]->asset_number)->assertDontSee($this->assets[1]->asset_number);
        $this->actingAs($this->manager)->get('/verification/'.$project->id)->assertOk()->assertSee($this->assets[0]->asset_number)->assertSee($this->assets[1]->asset_number);
        $this->assertSame(2, CurrentOrganisation::run($this->team->id, fn () => VerificationRecord::query()->count()));
    }
}
