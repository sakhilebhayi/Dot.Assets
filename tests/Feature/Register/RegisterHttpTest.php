<?php

namespace Tests\Feature\Register;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\Department;
use App\Models\Location;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class RegisterHttpTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_the_owner_is_made_administrator_on_the_first_visit_and_a_colleague_with_no_role_sees_nothing(): void
    {
        [$team, $owner] = $this->company();
        $colleague = $this->member($team, Role::ReadOnly);
        RoleAssignment::query()->forOrganisation($team->id)->where('user_id', $colleague->id)->delete();

        $this->actingAs($colleague->fresh())->get('/assets')->assertForbidden();

        $this->actingAs($owner)->get('/assets')->assertOk()->assertSee('The register is empty');
        $this->assertTrue(CurrentOrganisation::run($team->id, fn () => RoleAssignment::query()->where('user_id', $owner->id)->where('role', Role::SystemAdministrator->value)->exists()));
    }

    public function test_a_person_in_a_personal_workspace_is_told_to_choose_a_company(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->get('/assets')->assertForbidden()->assertSee('personal workspace');
    }

    public function test_registering_an_asset_through_the_form_then_approving_it_as_someone_else(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $s = $this->structure($team);

        $this->actingAs($creator)->post('/assets', [
            'description' => 'Server rack', 'category_id' => $s['category']->id, 'department_id' => $s['department']->id, 'acquisition_cost' => '45 000.50', 'current_value' => '40000',
            'depreciation_method' => 'straight_line', 'useful_life_months' => 60, 'status' => 'active', 'condition' => 'new', 'ownership' => 'owned', 'lifecycle' => 'in_service',
        ])->assertRedirect();

        $asset = Asset::query()->forOrganisation($team->id)->firstOrFail();
        $this->assertSame(4500050, $asset->acquisition_cost_cents);
        $this->assertTrue($asset->pending_approval);

        $request = $asset->approvals()->forOrganisation($team->id)->firstOrFail();
        $this->actingAs($creator)->get('/approvals')->assertOk()->assertSee('Waiting for someone else');
        $this->actingAs($creator)->post('/approvals/'.$request->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertTrue($asset->fresh()->pending_approval);

        $this->actingAs($approver)->get('/approvals')->assertOk()->assertSee('Server rack')->assertSee('Approve');
        $this->actingAs($approver)->post('/approvals/'.$request->id.'/decide', ['decision' => 'approve', 'note' => 'Checked'])->assertSessionHas('status');
        $this->assertFalse($asset->fresh()->pending_approval);

        $this->actingAs($creator)->get('/assets/'.$asset->id)->assertOk()->assertSee('Server rack')->assertSee('History');
    }

    public function test_an_invalid_form_is_refused_with_messages_and_nothing_is_saved(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);

        $this->actingAs($creator)->post('/assets', ['description' => '', 'acquisition_cost' => 'lots', 'depreciation_method' => 'straight_line', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'lifecycle' => 'retired'])
            ->assertSessionHasErrors(['description', 'acquisition_cost', 'useful_life_months', 'lifecycle']);

        $this->assertSame(0, Asset::query()->forOrganisation($team->id)->count());
    }

    public function test_a_reference_to_another_companys_department_is_refused(): void
    {
        [$a] = $this->company('A');
        [$b] = $this->company('B');
        $creator = $this->member($a, Role::AssetManager);
        $foreign = $this->structure($b);

        $this->actingAs($creator)->post('/assets', [
            'description' => 'Sneaky', 'department_id' => $foreign['department']->id, 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'lifecycle' => 'planned',
        ])->assertSessionHasErrors('department_id');
    }

    public function test_another_companys_asset_is_not_found_and_cannot_be_exported_or_approved(): void
    {
        [$a] = $this->company('A');
        [$b] = $this->company('B');
        $managerB = $this->member($b, Role::AssetManager);
        $approverB = $this->member($b, Role::FinanceManager);
        $asset = $this->approvedAsset($b, $managerB, $approverB, ['description' => 'Secret asset']);
        $adminA = $this->member($a, Role::SystemAdministrator);

        $this->actingAs($adminA)->get('/assets/'.$asset->id)->assertNotFound();
        $this->actingAs($adminA)->get('/assets/'.$asset->id.'/edit')->assertNotFound();
        $this->actingAs($adminA)->get('/assets')->assertOk()->assertDontSee('Secret asset');
        $this->actingAs($adminA)->get('/assets-export')->assertOk()->assertDontSee('Secret asset', false);
        $this->actingAs($adminA)->post('/assets/'.$asset->id.'/archive', ['reason' => 'x'])->assertNotFound();
    }

    public function test_a_department_manager_sees_and_edits_only_their_department(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $a = $this->structure($team);
        $b = $this->structure($team, 'B');
        $mine = $this->approvedAsset($team, $manager, $approver, ['description' => 'Mine', 'department_id' => $a['department']->id]);
        $theirs = $this->approvedAsset($team, $manager, $approver, ['description' => 'Theirs', 'department_id' => $b['department']->id]);
        $deptManager = $this->member($team, Role::DepartmentManager, $a['department']->id);

        $this->actingAs($deptManager)->get('/assets')->assertOk()->assertSee('Mine')->assertDontSee('Theirs');
        $this->actingAs($deptManager)->get('/assets/'.$mine->id.'/edit')->assertOk();
        $this->actingAs($deptManager)->get('/assets/'.$theirs->id)->assertForbidden();
        $this->actingAs($deptManager)->get('/assets/'.$theirs->id.'/edit')->assertForbidden();
        $this->actingAs($deptManager)->get('/assets/new')->assertForbidden();
    }

    public function test_a_read_only_person_can_look_but_not_change(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);
        $reader = $this->member($team, Role::ReadOnly);

        $this->actingAs($reader)->get('/assets/'.$asset->id)->assertOk()->assertDontSee('Move it through its lifecycle');
        $this->actingAs($reader)->put('/assets/'.$asset->id, ['description' => 'x'])->assertForbidden();
        $this->actingAs($reader)->post('/assets/'.$asset->id.'/transition', ['to' => 'procured', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($reader)->get('/assets-export')->assertForbidden();
        $this->actingAs($reader)->get('/audit')->assertForbidden();
        $this->actingAs($reader)->post('/access', ['user_id' => $reader->id, 'role' => 'system_administrator'])->assertForbidden();
    }

    public function test_the_filters_narrow_the_list_and_the_export_follows_them(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $this->approvedAsset($team, $manager, $approver, ['description' => 'Alpha laptop', 'serial_number' => 'SN-1']);
        $this->approvedAsset($team, $manager, $approver, ['description' => 'Beta chair', 'serial_number' => 'SN-2']);

        $this->actingAs($manager)->get('/assets?q=laptop')->assertSee('Alpha laptop')->assertDontSee('Beta chair');
        $this->actingAs($manager)->get('/assets?q=SN-2')->assertSee('Beta chair')->assertDontSee('Alpha laptop');
        $this->actingAs($manager)->get('/assets?q=%25')->assertDontSee('Alpha laptop');
        $this->actingAs($manager)->get('/assets?lifecycle=planned&sort=value&dir=desc')->assertOk()->assertSee('aria-sort="descending"', false);

        $csv = $this->actingAs($manager)->get('/assets-export?q=laptop')->assertOk()->streamedContent();
        $this->assertStringContainsString('Alpha laptop', $csv);
        $this->assertStringNotContainsString('Beta chair', $csv);
    }

    public function test_a_spreadsheet_formula_in_the_data_is_defused_in_both_exports(): void
    {
        [$team] = $this->company();
        $admin = $this->member($team, Role::SystemAdministrator);
        $approver = $this->member($team, Role::FinanceManager);
        $this->approvedAsset($team, $admin, $approver, ['description' => '=HYPERLINK("http://evil.test","click")']);

        $csv = $this->actingAs($admin)->get('/assets-export')->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);

        $audit = $this->actingAs($admin)->get('/audit-export')->streamedContent();
        $this->assertStringNotContainsString(',=HYPERLINK', $audit);
        $this->assertDatabaseHas('audit_entries', ['action' => 'asset.exported']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'audit.exported']);
    }

    public function test_structure_is_managed_by_those_allowed_and_codes_stay_unique(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $reader = $this->member($team, Role::ReadOnly);

        $this->actingAs($manager)->post('/structure/departments', ['code' => 'FIN', 'name' => 'Finance'])->assertRedirect('/structure/departments');
        $this->actingAs($manager)->post('/structure/departments', ['code' => 'FIN', 'name' => 'Again'])->assertSessionHasErrors('code');
        $this->actingAs($reader)->get('/structure/departments')->assertOk()->assertSee('Finance');
        $this->actingAs($reader)->post('/structure/departments', ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->actingAs($manager)->get('/structure/nonsense')->assertNotFound();

        $id = CurrentOrganisation::run($team->id, fn () => Department::query()->where('code', 'FIN')->value('id'));
        $this->actingAs($manager)->put('/structure/departments/'.$id, ['code' => 'FIN', 'name' => 'Finance and Admin'])->assertRedirect();
        $this->actingAs($manager)->post('/structure/departments/'.$id.'/archive')->assertRedirect();
        $this->actingAs($manager)->get('/structure/departments')->assertDontSee('Finance and Admin');
        $this->actingAs($manager)->get('/structure/departments?archived=1')->assertSee('Finance and Admin');
        $this->actingAs($manager)->post('/structure/departments/'.$id.'/restore')->assertRedirect();
        $this->assertDatabaseHas('audit_entries', ['action' => 'structure.updated']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'structure.archived']);
    }

    public function test_locations_nest_but_not_in_circles_or_too_deep(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);

        $this->actingAs($manager)->post('/structure/locations', ['code' => 'L0', 'name' => 'Site'])->assertRedirect();
        $parent = CurrentOrganisation::run($team->id, fn () => Location::query()->where('code', 'L0')->firstOrFail());

        for ($i = 1; $i <= 5; $i++) {
            $this->actingAs($manager)->post('/structure/locations', ['code' => 'L'.$i, 'name' => 'Level '.$i, 'parent_id' => $parent->id])->assertRedirect();
            $parent = CurrentOrganisation::run($team->id, fn () => Location::query()->where('code', 'L'.$i)->firstOrFail());
        }

        $this->actingAs($manager)->post('/structure/locations', ['code' => 'L6', 'name' => 'Too deep', 'parent_id' => $parent->id])->assertSessionHasErrors('parent_id');

        $top = CurrentOrganisation::run($team->id, fn () => Location::query()->where('code', 'L0')->firstOrFail());
        $this->actingAs($manager)->put('/structure/locations/'.$top->id, ['code' => 'L0', 'name' => 'Site', 'parent_id' => $parent->id])->assertSessionHasErrors('parent_id');
    }

    public function test_the_access_page_gives_and_takes_away_roles_and_protects_the_last_administrator(): void
    {
        [$team, $owner] = $this->company();
        $this->actingAs($owner)->get('/access')->assertOk()->assertSee('System Administrator');
        $colleague = $this->member($team, Role::ReadOnly);
        RoleAssignment::query()->forOrganisation($team->id)->where('user_id', $colleague->id)->delete();

        $this->actingAs($owner)->post('/access', ['user_id' => $colleague->id, 'role' => 'department_manager'])->assertSessionHasErrors('department_id');
        $this->actingAs($owner)->post('/access', ['user_id' => $colleague->id, 'role' => 'auditor'])->assertRedirect('/access');
        $this->actingAs($colleague->fresh())->get('/audit')->assertOk();

        $adminRow = RoleAssignment::query()->forOrganisation($team->id)->where('role', Role::SystemAdministrator->value)->firstOrFail();
        $this->actingAs($owner)->delete('/access/'.$adminRow->id)->assertSessionHasErrors('role');

        $auditorRow = RoleAssignment::query()->forOrganisation($team->id)->where('role', Role::Auditor->value)->firstOrFail();
        $this->actingAs($owner)->delete('/access/'.$auditorRow->id)->assertRedirect('/access');
        $this->actingAs($colleague->fresh())->get('/audit')->assertForbidden();
    }

    public function test_the_audit_page_filters_verifies_and_is_for_those_allowed(): void
    {
        [$team] = $this->company();
        $admin = $this->member($team, Role::SystemAdministrator);
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        $this->actingAs($admin)->get('/audit')->assertOk()->assertSee('asset.created')->assertSee('Show the change');
        $this->actingAs($admin)->get('/audit?action=asset.creation.approved&subject_type=asset&subject_id='.$asset->id)->assertOk()->assertSee('asset.creation.approved')->assertDontSee('data-label="What">asset.created', false);
        $this->actingAs($admin)->post('/audit/verify')->assertRedirect('/audit')->assertSessionHas('audit_verified', fn ($r) => $r['ok'] === true);
        $this->actingAs($manager)->get('/audit')->assertForbidden();
    }

    public function test_archive_and_lifecycle_through_the_screens(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        $this->actingAs($manager)->post('/assets/'.$asset->id.'/transition', ['to' => 'procured', 'reason' => 'Ordered'])->assertSessionHas('status', 'The asset has moved.');
        $this->actingAs($manager)->post('/assets/'.$asset->id.'/transition', ['to' => 'disposed', 'reason' => 'Nope'])->assertSessionHasErrors('lifecycle');
        $this->actingAs($manager)->post('/assets/'.$asset->id.'/archive', ['reason' => 'x'])->assertSessionHasErrors('archive');
        $this->actingAs($manager)->get('/assets/'.$asset->id)->assertOk()->assertSee('Procured');
    }

    public function test_a_sensitive_edit_through_the_form_becomes_a_request_the_screen_describes(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);
        $payload = ['description' => 'Laptop', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'acquisition_cost' => '15000.00', 'current_value' => '9000.00'];

        $this->actingAs($manager)->put('/assets/'.$asset->id, $payload)->assertSessionHasErrors('reason');
        $this->actingAs($manager)->put('/assets/'.$asset->id, $payload + ['reason' => 'Revalued'])->assertSessionHas('status', fn ($s) => str_contains($s, 'wait for someone else'));
        $this->assertSame(1200000, $asset->fresh()->current_value_cents);

        $this->actingAs($approver)->get('/approvals')->assertSee('Financial value change')->assertSee('Revalued');
    }

    public function test_the_history_names_the_places_it_mentions(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $s = $this->structure($team);
        $asset = $this->approvedAsset($team, $manager, $approver, ['department_id' => $s['department']->id, 'location_id' => $s['location']->id]);

        $this->actingAs($manager)->get('/assets/'.$asset->id)->assertOk()->assertSee('Finance')->assertDontSee('no. '.$s['department']->id);
    }
}
