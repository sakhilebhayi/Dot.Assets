<?php

namespace Tests\Feature\Access;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/**
 * Sign-in lands on the dashboard. The company owner's first visit there must make them System Administrator, otherwise the register links stay hidden
 * and the owner has no way in (live 2026-12-09: the owner signed in and could do nothing).
 */
class FirstSignInDashboardTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    private function roles(int $teamId): array
    {
        return CurrentOrganisation::run($teamId, fn () => RoleAssignment::query()->pluck('role')->map(fn ($r) => $r instanceof Role ? $r->value : $r)->all());
    }

    public function test_the_owner_opening_the_dashboard_becomes_system_administrator(): void
    {
        [$team, $owner] = $this->company();

        $this->actingAs($owner)->get('/dashboard')->assertOk()->assertDontSee('You have no role in this register yet.');

        $this->assertSame([Role::SystemAdministrator->value], $this->roles($team->id));
        $this->assertDatabaseHas('audit_entries', ['action' => 'access.bootstrapped', 'chain' => $team->id, 'actor_id' => $owner->id]);
    }

    public function test_a_colleague_opening_the_dashboard_first_gets_nothing(): void
    {
        [$team] = $this->company();
        $colleague = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);
        $team->users()->attach($colleague, ['role' => 'editor']);
        $colleague->switchTeam($team);

        $this->actingAs($colleague->fresh())->get('/dashboard')->assertOk()->assertSee('You have no role in this register yet.');

        $this->assertSame([], $this->roles($team->id));
    }

    public function test_a_personal_workspace_dashboard_still_opens_and_grants_nothing(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->get('/dashboard')->assertOk();

        $this->assertSame(0, RoleAssignment::withoutGlobalScopes()->count());
    }
}
