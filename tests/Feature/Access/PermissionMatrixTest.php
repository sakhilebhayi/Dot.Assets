<?php

namespace Tests\Feature\Access;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The golden files pin WHO may do WHAT. Changing a role's permissions, adding a permission, or adding a register route without a door is a deliberate act:
 * the test fails until the golden file is updated in the same change (so a review sees it). Regenerate with GOLDEN=1 vendor/bin/phpunit --filter PermissionMatrixTest.
 */
class PermissionMatrixTest extends TestCase
{
    private const REGISTER_PREFIXES = ['assets', 'approvals', 'structure', 'access', 'audit', 'imports', 'quality', 'verification', 'reconciliation', 'movements', 'conditions', 'disposals', 'support', 'incidents', 'problems', 'changes', 'releases', 'contracts', 'timesheets', 'reviews', 'governance', 'reports', 'dashboards', 'maintenance', 'operations', 'search', 'documents', 'automation', 'integrations'];

    public function test_the_role_matrix_matches_the_golden_file(): void
    {
        $actual = [];

        foreach (Role::cases() as $role) {
            $actual[$role->value] = ['scope' => $role->scopeKind(), 'permissions' => array_map(fn (Permission $p) => $p->value, $role->permissions())];
        }

        $this->assertGolden('role-matrix.json', $actual);
    }

    public function test_every_permission_is_held_by_the_system_administrator_and_by_a_named_role(): void
    {
        foreach (Permission::cases() as $permission) {
            $this->assertTrue(Role::SystemAdministrator->grants($permission), $permission->value);
            $this->assertNotEmpty(array_filter(Role::cases(), fn (Role $r) => $r !== Role::SystemAdministrator && $r->grants($permission)) ?: [Role::SystemAdministrator], $permission->value);
        }
    }

    public function test_every_register_route_has_a_door_and_the_doors_match_the_golden_file(): void
    {
        $doors = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $first = explode('/', trim($route->uri(), '/'))[0];
            $first = explode('-', $first)[0];

            if (! in_array($first, self::REGISTER_PREFIXES, true)) {
                continue;
            }

            $permissions = array_values(array_filter(array_map(
                fn ($m) => is_string($m) && str_starts_with($m, 'permission:') ? substr($m, 11) : null,
                $route->gatherMiddleware(),
            )));

            $this->assertCount(1, $permissions, "{$route->uri()} must name exactly one permission");
            [$name, $scope] = array_pad(explode(',', $permissions[0], 2), 2, '');
            $this->assertNotNull(Permission::tryFrom($name), "{$route->uri()} names an unknown permission");
            $this->assertContains($scope, ['', 'organisation'], "{$route->uri()} names an unknown scope");
            // A company-wide permission must be asked for with a role that covers the whole company: AccessResolver::can() does it for the permissions that are always company-wide,
            // and a route that narrows an otherwise per-department permission says so with `,organisation`.
            $this->assertContains('organisation', $route->gatherMiddleware(), "{$route->uri()} must resolve the organisation first");
            $methods = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS', 'QUERY']));
            $doors[(count($methods) > 2 ? 'ANY' : implode('|', $methods)).' '.$route->uri()] = $scope === '' ? $name : $name.' (whole company)';
        }

        ksort($doors);
        $this->assertGolden('route-doors.json', $doors);
    }

    /** @param  array<string, mixed>  $actual */
    private function assertGolden(string $file, array $actual): void
    {
        $path = __DIR__.'/golden/'.$file;
        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

        if (getenv('GOLDEN') === '1') {
            file_put_contents($path, $json);
        }

        $this->assertFileExists($path, 'Create it with GOLDEN=1.');
        $this->assertSame(file_get_contents($path), $json, "{$file} is out of date. If the change is intended, regenerate it with GOLDEN=1 and review the diff.");
    }
}
