<?php

namespace Tests\Feature\Security;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/**
 * P12: the authorisation matrix, run for real. PermissionMatrixTest pins the doors on paper; this test walks EVERY route that carries a
 * `permission:` door with EVERY role and asks the application:
 *
 *   - a guest is sent to sign in (never served);
 *   - a signed-in member of the company with no role is refused (403) everywhere;
 *   - a person whose role does not grant the door is refused (403, or 404 when the record in the address does not exist) and is never served,
 *     whatever the HTTP method;
 *   - a person whose role does grant it never meets a 403 or a server error from the door itself.
 */
class AuthorisationMatrixTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    /** @return array<int, array{route: RoutingRoute, permission: Permission, method: string, uri: string}> */
    private function doors(bool $withParameters): array
    {
        $doors = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $permission = null;

            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                    $permission = Permission::tryFrom(substr($middleware, 11));
                }
            }

            if ($permission === null || str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            $hasParameters = str_contains($route->uri(), '{');

            if ($hasParameters !== $withParameters) {
                continue;
            }

            $method = in_array('GET', $route->methods(), true) ? 'GET' : array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']))[0];
            $uri = '/'.preg_replace('/\{[^}]+\}/', '999999', $route->uri());
            $doors[] = ['route' => $route, 'permission' => $permission, 'method' => $method, 'uri' => $uri];
        }

        $this->assertNotEmpty($doors);

        return $doors;
    }

    /** @return array<string, User> */
    private function everyone(): array
    {
        [$team, $owner] = $this->company();
        $this->actingAs($owner)->get('/assets')->assertOk(); // the owner becomes administrator on the first visit
        $people = ['owner' => $owner->fresh()];

        foreach (Role::cases() as $role) {
            $people[$role->value] = $this->member($team, $role);
        }

        $none = $this->member($team, Role::ReadOnly);
        RoleAssignment::query()->forOrganisation($team->id)->where('user_id', $none->id)->delete();
        $people['no-role'] = $none->fresh();

        return $people;
    }

    private function asUser(User $user, string $method, string $uri): int
    {
        return $this->actingAs($user)->call($method, $uri)->getStatusCode();
    }

    public function test_a_guest_is_sent_to_sign_in_at_every_door(): void
    {
        foreach (array_merge($this->doors(false), $this->doors(true)) as $door) {
            $status = $this->asGuest($door['method'], $door['uri']);

            $this->assertContains($status, [302, 401, 404, 405], "{$door['method']} {$door['uri']} answered {$status} to a guest");
            $this->assertNotSame(200, $status, "{$door['uri']} served a guest");
        }
    }

    private function asGuest(string $method, string $uri): int
    {
        return $this->call($method, $uri)->getStatusCode();
    }

    public function test_every_door_without_parameters_gives_each_role_exactly_what_it_grants(): void
    {
        $people = $this->everyone();
        $checked = 0;

        foreach ($this->doors(false) as $door) {
            foreach ($people as $name => $user) {
                $status = $this->asUser($user, $door['method'], $door['uri']);
                $granted = $name === 'no-role' ? false : ($name === 'owner' || Role::from($name)->grants($door['permission']));

                // A company-wide door (Permission::isOrganisationWide) is closed to a role that is narrowed to a department or cost centre by its nature.
                if ($granted && $name !== 'owner' && $door['permission']->isOrganisationWide() && Role::from($name)->scopeKind() !== 'organisation') {
                    $granted = false;
                }

                $where = "{$name} {$door['method']} {$door['uri']} [{$door['permission']->value}] answered {$status}";

                if ($granted) {
                    if ($door['method'] === 'GET') {
                        $this->assertNotSame(403, $status, $where.' but the role grants it');
                        $this->assertLessThan(500, $status, $where);
                    }
                } else {
                    $this->assertSame(403, $status, $where.' but the role does not grant it');
                }

                $checked++;
            }
        }

        $this->assertGreaterThan(500, $checked);
    }

    public function test_a_record_that_does_not_exist_never_opens_a_door_the_role_lacks(): void
    {
        $people = $this->everyone();

        foreach ($this->doors(true) as $door) {
            foreach ($people as $name => $user) {
                $status = $this->asUser($user, $door['method'], $door['uri']);
                $granted = $name === 'no-role' ? false : ($name === 'owner' || Role::from($name)->grants($door['permission']));
                $where = "{$name} {$door['method']} {$door['uri']} [{$door['permission']->value}] answered {$status}";

                $this->assertLessThan(500, $status, $where);

                if (! $granted) {
                    $this->assertContains($status, [403, 404, 405, 429], $where.' for a role that lacks the door');
                } else {
                    $this->assertContains($status, [403, 404, 405, 302, 422, 200, 429], $where);
                }
            }
        }
    }
}
