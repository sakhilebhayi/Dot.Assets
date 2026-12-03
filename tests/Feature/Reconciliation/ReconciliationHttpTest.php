<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\ResolutionKind;
use App\Enums\Role;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRule;
use App\Models\ReconciliationRun;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/** The pages and forms: who may open what, the flow through the forms, the downloads, and that one company never reaches another's run or case. */
class ReconciliationHttpTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReconciliation();
        $this->asset('H-1');
        $this->asset('H-2', ['acquisition_cost_cents' => 2000000]);
        $this->financialRegister([['H-1', 10000, 8000, 'Asset H-1', '2024-06-01', '', 'CC1', 'no'], ['H-2', 21000, 8000, 'Asset H-2', '2024-06-01', '', 'CC1', 'no'], ['=CMD()', 100, 100, 'A formula', '2024-06-01', '', 'CC1', 'no']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReconciliation();
        parent::tearDown();
    }

    public function test_who_may_open_what(): void
    {
        $run = $this->reconcile();
        $case = $this->caseOf($run, 'cost_difference');
        $auditor = $this->member($this->team, Role::Auditor);
        $reader = $this->member($this->team, Role::ReadOnly);
        $scoped = $this->member($this->team, Role::AssetManager, CurrentOrganisation::run($this->team->id, fn () => Department::query()->value('id')));

        $this->actingAs($reader)->get('/reconciliation')->assertForbidden();
        $this->actingAs($scoped)->get('/reconciliation')->assertForbidden();
        $this->actingAs($auditor)->get('/reconciliation')->assertOk()->assertSee('Run '.$run->id);
        $this->actingAs($auditor)->get('/reconciliation/runs/'.$run->id)->assertOk()->assertSee('EX-')->assertDontSee('Do the same to the cases you ticked');
        $this->actingAs($auditor)->get('/reconciliation/cases/'.$case->id)->assertOk()->assertDontSee('Propose how to close it');
        $this->actingAs($auditor)->post('/reconciliation/runs', [])->assertForbidden();
        $this->actingAs($auditor)->post('/reconciliation/cases/'.$case->id.'/propose', [])->assertForbidden();
        $this->actingAs($auditor)->get('/reconciliation-rules')->assertForbidden();
        $this->actingAs($this->uploader)->get('/reconciliation-rules')->assertForbidden();
        $this->actingAs($this->approver)->get('/reconciliation-rules')->assertOk();
        $this->actingAs($this->uploader)->post('/reconciliation/runs/'.$run->id.'/signoff')->assertForbidden();
    }

    public function test_the_whole_flow_through_the_forms(): void
    {
        $this->actingAs($this->uploader)->post('/reconciliation/runs', [])->assertRedirect();
        $run = ReconciliationRun::query()->forOrganisation($this->team->id)->firstOrFail();
        $case = $this->caseOf($run, 'cost_difference');

        $this->actingAs($this->uploader)->get('/reconciliation/runs/'.$run->id.'/status')->assertOk()->assertJsonPath('status', 'completed');
        $this->actingAs($this->uploader)->post('/reconciliation/cases/'.$case->id.'/assign', ['owner_id' => $this->approver->id, 'due_on' => now()->addDays(5)->toDateString()])->assertRedirect();
        $this->actingAs($this->uploader)->post('/reconciliation/cases/'.$case->id.'/propose', ['resolution' => 'update_register', 'reason' => 'Invoice says R21 000'])->assertRedirect();
        $this->actingAs($this->uploader)->post('/reconciliation/cases/'.$case->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('case');
        $this->actingAs($this->approver)->post('/reconciliation/cases/'.$case->id.'/decide', ['decision' => 'approve', 'note' => 'Seen the invoice'])->assertRedirect();

        $this->assertSame('resolved', $case->refresh()->status->value);
        $this->actingAs($this->approver)->get('/reconciliation/cases/'.$case->id)->assertOk()->assertSee('Resolved')->assertSee('history', false);
    }

    public function test_the_bulk_form_only_touches_cases_of_that_run(): void
    {
        $run = $this->reconcile();
        $mine = $this->caseOf($run, 'cost_difference');
        $other = $this->reconcile([], true);
        $theirs = $this->caseOf($other, 'cost_difference');

        $this->actingAs($this->uploader)->post('/reconciliation/runs/'.$other->id.'/bulk', ['action' => 'propose', 'ids' => [$mine->id, $theirs->id], 'resolution' => 'accept_variance', 'reason' => 'Known timing difference'])->assertRedirect();

        $this->assertSame('proposed', $theirs->refresh()->status->value);
        $this->assertNotSame('proposed', $mine->refresh()->status->value, 'a case of another run is never reached through this run');
    }

    public function test_the_csv_download_defuses_a_formula_and_is_audited(): void
    {
        $run = $this->reconcile();

        $body = $this->actingAs($this->approver)->get('/reconciliation/runs/'.$run->id.'/export')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();

        $this->assertStringContainsString("'=CMD()", $body);
        $this->assertStringNotContainsString(',=CMD()', $body);
        $this->assertDatabaseHas('audit_entries', ['organisation_id' => $this->team->id, 'action' => 'reconciliation.exported']);
    }

    public function test_rules_are_validated_and_saved_with_a_trail(): void
    {
        $this->actingAs($this->approver)->put('/reconciliation-rules', ['possible_threshold' => 95, 'high_threshold' => 80])->assertSessionHasErrors('possible_threshold');
        $this->actingAs($this->approver)->put('/reconciliation-rules', ['possible_threshold' => 60, 'high_threshold' => 85, 'auto_link_threshold' => 50])->assertSessionHasErrors('auto_link_threshold');
        $this->actingAs($this->approver)->put('/reconciliation-rules', ['possible_threshold' => 60, 'high_threshold' => 85, 'cost_tolerance_cents' => 'lots'])->assertSessionHasErrors('cost_tolerance_cents');
        $this->actingAs($this->approver)->put('/reconciliation-rules', ['possible_threshold' => 60, 'high_threshold' => 85, 'auto_link_threshold' => 0, 'cost_tolerance_cents' => 250, 'match_asset_number' => 1])->assertRedirect(route('reconciliation.rules'));

        $this->assertSame(250, CurrentOrganisation::run($this->team->id, fn () => ReconciliationRule::query()->firstOrFail()->cost_tolerance_cents));
        $this->assertDatabaseHas('audit_entries', ['organisation_id' => $this->team->id, 'action' => 'reconciliation.rules_changed']);
    }

    public function test_another_company_never_reaches_this_companys_run_or_case(): void
    {
        $run = $this->reconcile();
        $case = $this->caseOf($run, 'cost_difference');
        [$otherTeam, $otherOwner] = $this->company('Other Ltd');
        $outsider = $this->member($otherTeam, Role::SystemAdministrator);

        $this->actingAs($outsider)->get('/reconciliation/runs/'.$run->id)->assertNotFound();
        $this->actingAs($outsider)->get('/reconciliation/runs/'.$run->id.'/status')->assertNotFound();
        $this->actingAs($outsider)->get('/reconciliation/runs/'.$run->id.'/export')->assertNotFound();
        $this->actingAs($outsider)->get('/reconciliation/cases/'.$case->id)->assertNotFound();
        $this->actingAs($outsider)->post('/reconciliation/cases/'.$case->id.'/propose', ['resolution' => 'accept_variance', 'reason' => 'Not mine to touch'])->assertNotFound();
        $this->actingAs($outsider)->get('/reconciliation')->assertOk()->assertDontSee('Run '.$run->id);
        $this->assertSame('open', $case->refresh()->status->value);
        $this->assertNotNull($otherOwner);
    }

    public function test_a_company_cannot_start_a_run_from_another_companys_import(): void
    {
        $batchId = ImportBatch::query()->forOrganisation($this->team->id)->where('kind', 'financial_register')->value('id');
        [$otherTeam] = $this->company('Other Ltd');
        $outsider = $this->member($otherTeam, Role::SystemAdministrator);

        $this->actingAs($outsider)->post('/reconciliation/runs', ['financial_batch_id' => $batchId])->assertSessionHasErrors('run');
        $this->assertSame(0, ReconciliationRun::query()->forOrganisation($otherTeam->id)->count());
        $this->assertSame(ResolutionKind::FlagFinance, ResolutionKind::from('flag_finance'));
        $this->assertSame(0, ReconciliationException::query()->forOrganisation($otherTeam->id)->count());
    }
}
