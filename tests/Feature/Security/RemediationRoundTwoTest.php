<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\Department;
use App\Models\SupportCall;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Http\Livewire\CreateTeamForm;
use Livewire\Livewire;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * EA round 2: nobody makes a company on this side (F1); a role narrowed to a department does not read, search, create or count outside it (F2, F3, F4).
 */
class RemediationRoundTwoTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $a;

    /** @var array<string, mixed> */
    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
        $this->a = $this->structure($this->team, 'A');
        $this->b = $this->structure($this->team, 'B');
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    private function narrowed(Role $role): User
    {
        return $this->member($this->team, $role, (int) $this->a['department']->id);
    }

    private function assetIn(Department $department, string $description): Asset
    {
        return $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => $description, 'department_id' => $department->id]);
    }

    // ---- F1: nobody makes a company here ----

    public function test_a_signed_in_person_cannot_make_their_own_company(): void
    {
        $person = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);

        $this->actingAs($person)->get('/teams/create')->assertForbidden();

        $this->actingAs($person);
        Livewire::test(CreateTeamForm::class)->set(['state' => ['name' => 'My own company']])->call('createTeam')->assertForbidden();

        $this->assertSame(0, Team::query()->where('name', 'My own company')->count());
    }

    public function test_outside_local_and_tests_a_team_without_an_infodot_uuid_holds_no_register(): void
    {
        $person = $this->member($this->team, Role::SystemAdministrator);

        $this->assertNotNull(CurrentOrganisation::forUser($person), 'in tests a company without a uuid still works (the factories build them that way)');

        $this->app->detectEnvironment(fn () => 'production');

        $this->assertNull(CurrentOrganisation::forUser($person->fresh()), 'in production a team InfoDot has not vouched for is not a company');

        $this->team->forceFill(['infodot_team_uuid' => '11111111-1111-4111-8111-111111111111'])->save();
        $this->assertNotNull(CurrentOrganisation::forUser($person->fresh()), 'with InfoDot\'s uuid it is');
    }

    // ---- F2: support calls and change requests ----

    public function test_a_narrowed_role_does_not_read_support_calls_or_changes_about_another_departments_assets(): void
    {
        $assetB = $this->assetIn($this->b['department'], 'Department B server');
        $assetA = $this->assetIn($this->a['department'], 'Department A server');
        $callB = $this->logCall($this->requester, ['title' => 'B server down', 'asset_ids' => [$assetB->id]]);
        $callA = $this->logCall($this->requester, ['title' => 'A server down', 'asset_ids' => [$assetA->id]]);
        $changeB = $this->change($this->engineer, $assetB);
        $changeA = $this->change($this->engineer, $assetA);

        foreach ([Role::AssetManager, Role::Executive, Role::ReadOnly] as $role) {
            $person = $this->narrowed($role);
            app(AccessResolver::class)->flush();

            if ($role !== Role::ReadOnly) {
                $this->actingAs($person)->get(route('support.show', $callB))->assertForbidden();
                $this->actingAs($person)->get(route('support.index'))->assertDontSee('B server down');
                $this->actingAs($person)->get(route('search.index', ['q' => 'server down']))->assertDontSee($callB->reference);
            }

            $this->actingAs($person)->get(route('changes.show', $changeB))->assertForbidden("a {$role->value} narrowed to department A must not open a change about a B asset");
            $this->actingAs($person)->get(route('changes.index', ['show' => 'all']))->assertOk()->assertDontSee($changeB->reference)->assertSee($changeA->reference);
            $this->actingAs($person)->get(route('changes.show', $changeA))->assertOk();
        }
    }

    public function test_a_whole_company_role_still_reads_every_call_and_change(): void
    {
        $assetB = $this->assetIn($this->b['department'], 'Department B server');
        $callB = $this->logCall($this->requester, ['title' => 'B server down', 'asset_ids' => [$assetB->id]]);
        $changeB = $this->change($this->engineer, $assetB);

        $this->actingAs($this->desk)->get(route('support.show', $callB))->assertOk();
        $this->actingAs($this->executive)->get(route('changes.show', $changeB))->assertOk();
        $this->actingAs($this->auditor)->get(route('support.index'))->assertSee('B server down');
    }

    public function test_the_person_who_logged_the_call_still_sees_it(): void
    {
        $narrowed = $this->narrowed(Role::AssetManager);
        $mine = $this->logCall($narrowed, ['title' => 'My own call']);

        $this->actingAs($narrowed)->get(route('support.show', $mine))->assertOk();
        $this->assertInstanceOf(SupportCall::class, $mine);

        $assetB = $this->assetIn($this->b['department'], 'Department B server');
        $this->assertThrows(fn () => $this->logCall($narrowed, ['title' => 'Not mine to log', 'asset_ids' => [$assetB->id]]), \Throwable::class);
        $this->assertInstanceOf(ChangeRequest::class, $this->change($this->engineer, $assetB));
    }

    // ---- F3: creating in another department ----

    public function test_a_narrowed_role_cannot_register_an_asset_in_another_department(): void
    {
        $narrowed = $this->narrowed(Role::AssetManager);

        $this->inOrg(function () use ($narrowed): void {
            $this->assertThrows(
                fn () => app(AssetChanges::class)->create($narrowed, ['description' => 'Strays', 'department_id' => $this->b['department']->id]),
                ValidationException::class,
            );
            $this->assertThrows(
                fn () => app(AssetChanges::class)->create($narrowed, ['description' => 'No department named']),
                ValidationException::class,
            );

            $own = app(AssetChanges::class)->create($narrowed, ['description' => 'In my department', 'department_id' => $this->a['department']->id]);
            $this->assertNotNull($own->getKey());
        });

        $this->assertSame(0, Asset::query()->withoutGlobalScopes()->where('description', 'Strays')->count());
    }

    public function test_an_unrestricted_role_registers_anywhere(): void
    {
        $this->inOrg(function (): void {
            $asset = app(AssetChanges::class)->create($this->assetManager, ['description' => 'Anywhere', 'department_id' => $this->b['department']->id]);
            $this->assertNotNull($asset->getKey());
        });
    }

    // ---- F4: the number is not confirmed to someone who cannot see the asset ----

    public function test_a_duplicate_number_gets_the_same_plain_answer_for_a_narrowed_role(): void
    {
        $this->assetIn($this->b['department'], 'Hidden asset');
        $existing = $this->inOrg(fn () => Asset::query()->where('description', 'Hidden asset')->firstOrFail());
        $narrowed = $this->narrowed(Role::AssetManager);

        $response = $this->actingAs($narrowed)->post(route('assets.store'), [
            'asset_number' => $existing->asset_number, 'description' => 'Copy', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned',
            'lifecycle' => 'registered', 'department_id' => $this->a['department']->id,
        ]);

        $response->assertSessionHasErrors('asset_number');
        $this->assertStringNotContainsString('already been taken', (string) session('errors')->first('asset_number'));
    }

    public function test_the_dashboard_headcount_is_not_shown_to_a_narrowed_role(): void
    {
        $this->actingAs($this->narrowed(Role::AssetManager))->get(route('dashboard'))->assertOk()->assertDontSee('in this workspace');
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('in this workspace');
    }

    public function test_the_refusal_page_names_what_is_needed_and_who_carries_it(): void
    {
        $this->actingAs($this->narrowed(Role::AssetManager))->get('/audit')->assertForbidden()
            ->assertSee('This page needs the permission', false)->assertSee('Roles that carry it', false)->assertSee('Ask a System Administrator', false);
    }

    public function test_when_infodot_cannot_be_asked_the_last_clear_answer_stands_and_with_none_the_area_waits(): void
    {
        $uuid = '22222222-2222-4222-8222-222222222222';
        $this->team->forceFill(['infodot_team_uuid' => $uuid])->save();
        config(['ecosystem.infodot.secret' => 'service-secret', 'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem', 'ecosystem.infodot.entitlement_check' => true]);
        Http::fake(['*' => Http::response('down', 500)]);
        Cache::flush();
        $this->app->detectEnvironment(fn () => 'production');
        $admin = $this->admin->fresh();

        // Nothing known and InfoDot down: nobody knows whether the company is licensed, so the signed-in area waits (503), it does not open.
        $this->actingAs($admin)->get('/dashboard')->assertStatus(503)->assertHeader('Retry-After', '60');

        // A clear answer under six hours old stands in while InfoDot is down.
        Cache::flush();
        Cache::put('infodot:entitlement:assets:'.$uuid.':last', ['answer' => ['entitled' => true, 'status' => 'active', 'available' => true, 'message' => null], 'at' => time() - 3600], 21600);
        $this->actingAs($admin)->get('/dashboard')->assertOk();

        // An answer older than that no longer counts.
        Cache::flush();
        Cache::put('infodot:entitlement:assets:'.$uuid.':last', ['answer' => ['entitled' => true, 'status' => 'active', 'available' => true, 'message' => null], 'at' => time() - 25000], 21600);
        $this->actingAs($admin)->get('/dashboard')->assertStatus(503);
    }
}
