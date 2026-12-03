<?php

namespace Tests\Feature\Access;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\AnonymiseUser;
use App\Services\Access\OrganisationBootstrap;
use App\Services\Access\RoleAssignments;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_the_owner_becomes_administrator_once_and_nobody_else_gets_anything(): void
    {
        [$team, $owner] = $this->company();
        $colleague = User::factory()->withPersonalTeam()->create();
        $team->users()->attach($colleague, ['role' => 'editor']);
        $colleague->switchTeam($team);

        $bootstrap = app(OrganisationBootstrap::class);

        $this->assertFalse($bootstrap->ensureOwnerIsAdministrator($colleague->fresh(), $team), 'only the InfoDot owner');
        $this->assertTrue($bootstrap->ensureOwnerIsAdministrator($owner, $team));
        $this->assertFalse($bootstrap->ensureOwnerIsAdministrator($owner, $team), 'once');

        $this->actingAs($colleague->fresh());
        $this->assertFalse(app(AccessResolver::class)->can($colleague->fresh(), Permission::AssetsView));
        $this->assertSame(0, Asset::query()->count());

        $this->assertDatabaseHas('audit_entries', ['action' => 'access.bootstrapped', 'chain' => $team->id, 'actor_id' => $owner->id]);
    }

    public function test_each_role_grants_what_the_golden_matrix_says_and_a_department_manager_sees_only_their_department(): void
    {
        [$team] = $this->company();
        $admin = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $a = $this->structure($team);
        $b = $this->structure($team, 'B');
        $inA = $this->approvedAsset($team, $admin, $approver, ['description' => 'In A', 'department_id' => $a['department']->id, 'cost_centre_id' => $a['cost_centre']->id]);
        $inB = $this->approvedAsset($team, $admin, $approver, ['description' => 'In B', 'department_id' => $b['department']->id, 'cost_centre_id' => $b['cost_centre']->id]);
        $none = $this->approvedAsset($team, $admin, $approver, ['description' => 'Nowhere']);

        $deptManager = $this->member($team, Role::DepartmentManager, $a['department']->id);
        $ccManager = $this->member($team, Role::CostCentreManager, null, $b['cost_centre']->id);
        $auditor = $this->member($team, Role::Auditor);
        $desk = $this->member($team, Role::ServiceDesk);

        $names = fn (User $u) => (function () use ($u) {
            $this->actingAs($u);
            app(AccessResolver::class)->flush();

            return Asset::query()->visibleTo($u)->orderBy('description')->pluck('description')->all();
        })();

        $this->assertSame(['In A'], $names($deptManager));
        $this->assertSame(['In B'], $names($ccManager));
        $this->assertSame(['In A', 'In B', 'Nowhere'], $names($auditor));
        $this->assertSame([], $names($desk), 'support roles hold no register permission yet');

        $this->actingAs($deptManager);
        app(AccessResolver::class)->flush();
        $this->assertTrue(app(AccessResolver::class)->canOn($deptManager, Permission::AssetsUpdate, $inA));
        $this->assertFalse(app(AccessResolver::class)->canOn($deptManager, Permission::AssetsUpdate, $inB));
        $this->assertFalse(app(AccessResolver::class)->canOn($deptManager, Permission::AssetsApprove, $inA), 'a department manager does not approve');
        $this->assertFalse(app(AccessResolver::class)->canOn($deptManager, Permission::AssetsView, $none), 'an asset with no department is outside a department role');
    }

    public function test_a_person_sees_nothing_in_a_company_they_hold_no_role_in(): void
    {
        [$a] = $this->company('A');
        [$b] = $this->company('B');
        $manager = $this->member($a, Role::AssetManager);
        $approver = $this->member($a, Role::FinanceManager);
        $this->approvedAsset($a, $manager, $approver);

        $stranger = $this->member($b, Role::AssetManager);
        $this->actingAs($stranger);

        $this->assertSame(0, Asset::query()->visibleTo($stranger)->count());
        $this->assertSame(0, Asset::query()->forOrganisation($b->id)->count());
    }

    public function test_department_and_cost_centre_roles_need_their_scope_and_the_last_administrator_stays(): void
    {
        [$team, $owner] = $this->company();
        app(OrganisationBootstrap::class)->ensureOwnerIsAdministrator($owner, $team);
        $person = $this->member($team, Role::ReadOnly);
        $s = $this->structure($team);
        $this->actingAs($owner);
        $assign = app(RoleAssignments::class);

        CurrentOrganisation::run($team->id, function () use ($assign, $owner, $person, $s, $team) {
            try {
                $assign->assign($owner, $person, Role::DepartmentManager);
                $this->fail('a department role needs a department');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('department_id', $e->errors());
            }

            $assignment = $assign->assign($owner, $person, Role::DepartmentManager, $s['department']->id);
            $this->assertSame($s['department']->id, $assignment->department_id);

            try {
                $assign->assign($owner, $person, Role::DepartmentManager, $s['department']->id);
                $this->fail('duplicate');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }

            $stranger = User::factory()->withPersonalTeam()->create();

            try {
                $assign->assign($owner, $stranger, Role::ReadOnly);
                $this->fail('not part of the company');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('user_id', $e->errors());
            }

            $adminAssignment = RoleAssignment::query()->where('role', Role::SystemAdministrator->value)->firstOrFail();

            try {
                $assign->revoke($owner, $adminAssignment);
                $this->fail('lockout');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }

            $assign->revoke($owner, $assignment);
            $this->assertSame(0, RoleAssignment::query()->where('role', Role::DepartmentManager->value)->count());
            $this->assertTrue(app(AuditLog::class)->verify($team->id)['ok']);
        });

        $this->assertDatabaseHas('audit_entries', ['action' => 'access.assigned', 'chain' => $team->id]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'access.revoked', 'chain' => $team->id]);
    }

    public function test_deleting_an_account_anonymises_and_the_trail_keeps_pointing_at_the_same_row(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);
        $managerId = $manager->id;
        $beforeEntries = DB::table('audit_entries')->where('actor_id', $managerId)->count();
        $this->assertGreaterThan(0, $beforeEntries);

        app(AnonymiseUser::class)->handle($manager);

        $user = User::query()->findOrFail($managerId);
        $this->assertSame(AnonymiseUser::FORMER_NAME, $user->name);
        $this->assertStringEndsWith('@deleted.invalid', $user->email);
        $this->assertNull($user->infodot_user_uuid);
        $this->assertSame(0, DB::table('role_assignments')->where('user_id', $managerId)->count());
        $this->assertSame(0, DB::table('team_user')->where('user_id', $managerId)->count());

        $this->assertGreaterThanOrEqual($beforeEntries, DB::table('audit_entries')->where('actor_id', $managerId)->count());
        CurrentOrganisation::run($team->id, fn () => $this->assertSame(AnonymiseUser::FORMER_NAME, AuditEntry::query()->where('actor_id', $managerId)->firstOrFail()->actor->name));
        $this->assertTrue(app(AuditLog::class)->verify($team->id)['ok'], 'anonymising a person never touches the chain');
        $this->assertDatabaseHas('assets', ['id' => $asset->id, 'created_by' => $managerId]);
    }

    public function test_deleting_the_last_administrator_is_refused(): void
    {
        [$team, $owner] = $this->company();
        app(OrganisationBootstrap::class)->ensureOwnerIsAdministrator($owner, $team);

        $this->expectException(ValidationException::class);
        app(AnonymiseUser::class)->handle($owner);
    }
}
