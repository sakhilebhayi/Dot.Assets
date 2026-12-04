<?php

namespace Tests\Feature\Security;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\RoleAssignments;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * EA review F1 and F2: a role narrowed to one department or cost centre has no door that is about the whole company, and cannot widen itself.
 * Before, a System Administrator narrowed to one department could give themselves the unrestricted role, and a narrowed Auditor read the whole audit trail.
 */
class NarrowedRoleDoorsTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
        $this->s = $this->structure($this->team);
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    private function narrowed(Role $role): User
    {
        return $this->member($this->team, $role, (int) $this->s['department']->id);
    }

    public function test_a_narrowed_system_administrator_cannot_give_themselves_the_whole_company(): void
    {
        $narrowed = $this->narrowed(Role::SystemAdministrator);

        $this->actingAs($narrowed)->post(route('access.store'), ['user_id' => $narrowed->id, 'role' => Role::SystemAdministrator->value])->assertForbidden();
        $this->actingAs($narrowed)->post(route('access.store'), ['user_id' => $narrowed->id, 'role' => 'auditor'])->assertForbidden();

        $this->assertSame(0, RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $narrowed->id)->whereNull('department_id')->count(), 'no unrestricted role was given');
    }

    public function test_the_service_refuses_too_not_only_the_screen(): void
    {
        $narrowed = $this->narrowed(Role::SystemAdministrator);
        $assignment = RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $narrowed->id)->firstOrFail();

        $this->inOrg(function () use ($narrowed, $assignment): void {
            $this->assertThrows(fn () => app(RoleAssignments::class)->assign($narrowed, $narrowed, Role::SystemAdministrator), AuthorizationException::class);
            $this->assertThrows(fn () => app(RoleAssignments::class)->revoke($narrowed, $assignment), AuthorizationException::class);
        });
    }

    public function test_an_unrestricted_system_administrator_still_gives_and_takes_away_roles(): void
    {
        $this->actingAs($this->admin)->post(route('access.store'), ['user_id' => $this->other->id, 'role' => Role::Auditor->value])->assertRedirect(route('access.index'));
        $this->assertTrue($this->inOrg(fn () => RoleAssignment::query()->where('user_id', $this->other->id)->where('role', Role::Auditor->value)->exists()));
    }

    /** @return list<array{0: string, 1: string}> every company-wide GET page that takes no record number: its address and the permission that guards it */
    private function companyWideDoors(): array
    {
        $doors = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'permission:')) {
                    continue;
                }

                [$name, $scope] = array_pad(explode(',', substr($middleware, 11), 2), 2, '');
                $permission = Permission::tryFrom($name);

                if ($permission !== null && ($permission->isOrganisationWide() || $scope === 'organisation')) {
                    $doors[] = [$route->uri(), $name];
                }
            }
        }

        return $doors;
    }

    public function test_the_door_list_is_not_empty_and_names_the_ones_the_review_found(): void
    {
        $uris = array_column($this->companyWideDoors(), 0);

        foreach (['audit', 'audit-export', 'access', 'integrations', 'integrations/webhooks', 'integrations/sources', 'operations/security'] as $expected) {
            $this->assertContains($expected, $uris, "the matrix covers /{$expected}");
        }
    }

    public function test_every_company_wide_page_is_closed_to_every_role_narrowed_to_a_department_and_open_to_the_unrestricted_one(): void
    {
        $narrowedRoles = [Role::SystemAdministrator, Role::Auditor, Role::AssetManager, Role::FinanceManager, Role::Executive, Role::ReadOnly, Role::ServiceDesk, Role::VerificationOfficer];
        $people = [];

        foreach ($narrowedRoles as $role) {
            $people[$role->value] = $this->narrowed($role);
        }

        foreach ($this->companyWideDoors() as [$uri, $permission]) {
            foreach ($people as $roleName => $person) {
                app(AccessResolver::class)->flush();
                $this->actingAs($person)->get('/'.$uri)->assertForbidden("a {$roleName} narrowed to one department must not open /{$uri} ({$permission})");
            }

            app(AccessResolver::class)->flush();
            $status = $this->actingAs($this->admin)->get('/'.$uri)->getStatusCode();
            $this->assertNotSame(403, $status, "the unrestricted System Administrator opens /{$uri}");
        }
    }

    public function test_a_narrowed_auditor_sees_no_audit_rows_and_cannot_export_or_verify(): void
    {
        $auditor = $this->member($this->team, Role::Auditor, (int) $this->s['department']->id);

        $this->actingAs($auditor)->get('/audit')->assertForbidden();
        $this->actingAs($auditor)->get('/audit-export')->assertForbidden();
        $this->actingAs($auditor)->post('/audit/verify')->assertForbidden();

        // The same person with an unrestricted Auditor role does read it.
        $whole = $this->member($this->team, Role::Auditor);
        $this->actingAs($whole)->get('/audit')->assertOk();
    }
}
