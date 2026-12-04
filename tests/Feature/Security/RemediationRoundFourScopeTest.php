<?php

namespace Tests\Feature\Security;

use App\Enums\AssetCondition;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Movement;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Notifications\SupportNotice;
use App\Services\Access\AccessResolver;
use App\Services\Api\ApiTokens;
use App\Services\Condition\Conditions;
use App\Services\Movement\Movements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * EA round 4: the condition pages, mixed movements, an empty scope and the approver notices respect the department a role is narrowed to.
 */
class RemediationRoundFourScopeTest extends TestCase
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

    private function inService(string $description, array $s): Asset
    {
        return $this->approvedAsset($this->team, $this->admin, $this->assetManager, [
            'description' => $description, 'lifecycle' => 'in_service', 'department_id' => $s['department']->id, 'cost_centre_id' => $s['cost_centre']->id,
            'location_id' => $s['location']->id, 'category_id' => $s['category']->id, 'custodian_id' => $s['custodian']->id,
        ]);
    }

    public function test_the_condition_counts_and_lists_cover_only_the_departments_the_role_covers(): void
    {
        $mine = $this->inService('Own projector', $this->a);
        $theirs = $this->inService('Their projector', $this->b);
        $this->inOrg(fn () => app(Conditions::class)->assess($this->admin, $theirs, AssetCondition::Poor, 'their note'));
        $narrowed = $this->member($this->team, Role::AssetManager, (int) $this->a['department']->id);

        $this->inOrg(function () use ($narrowed): void {
            $svc = app(Conditions::class);
            $all = $svc->summary(null, $this->admin);
            $own = $svc->summary(null, $narrowed);

            $this->assertSame(2, $all['total']);
            $this->assertSame(1, $own['total'], 'the headline count covers only the person\'s own department');
            $this->assertSame(1, $own['due']);
            $this->assertSame(0, $own['deteriorated']);
            $this->assertSame(1, $all['deteriorated']);
            $this->assertSame(['Own projector'], $svc->due(null, $narrowed)->pluck('description')->all());
        });

        $this->actingAs($narrowed)->get(route('conditions.index'))->assertOk()->assertSee('Own projector')->assertDontSee('Their projector');
        $this->actingAs($narrowed)->get(route('conditions.index', ['view' => 'recent']))->assertOk()->assertDontSee('their note')->assertDontSee('Their projector');
        $this->assertNotNull($mine);
    }

    public function test_an_assignment_with_no_department_and_no_cost_centre_covers_nothing(): void
    {
        $this->inService('Own projector', $this->a);
        $user = $this->member($this->team, Role::DepartmentManager, (int) $this->a['department']->id);
        $this->inOrg(fn () => RoleAssignment::query()->where('user_id', $user->id)->update(['department_id' => null, 'cost_centre_id' => null]));
        app(AccessResolver::class)->flush();

        $this->inOrg(function () use ($user): void {
            $this->assertSame(0, app(AccessResolver::class)->limitAssets(Asset::query(), $user->fresh())->count(), 'a narrowed role with no scope fails closed');
        });
    }

    public function test_a_movement_that_carries_another_departments_asset_is_not_shown_to_a_narrowed_role(): void
    {
        $mine = $this->inService('Own laptop', $this->a);
        $theirs = $this->inService('MARKER-OTHER-LAPTOP', $this->b);
        $c = $this->structure($this->team, 'C');
        $movement = $this->inOrg(fn () => app(Movements::class)->request($this->admin, [(int) $mine->id, (int) $theirs->id], ['location_id' => $c['location']->id], 'MARKER-MOVE-REASON', now()->toDateString()));
        $own = $this->inOrg(fn () => app(Movements::class)->request($this->admin, [(int) $this->inService('Second own', $this->a)->id], ['location_id' => $c['location']->id], 'Own reason', now()->toDateString()));
        $narrowed = $this->member($this->team, Role::AssetManager, (int) $this->a['department']->id);

        $this->actingAs($narrowed)->get(route('movements.show', $movement))->assertForbidden();
        $this->actingAs($narrowed)->get(route('movements.index'))->assertOk()->assertDontSee('MARKER-MOVE-REASON')->assertSee($own->reference);
        $this->actingAs($narrowed)->get(route('movements.show', $own))->assertOk();

        $token = $this->inOrg(fn () => app(ApiTokens::class)->create($narrowed, 'Test token', ['movements.view'], 30)['plain']);
        $call = function (string $uri) use ($token) {
            app('auth')->forgetGuards();
            app(AccessResolver::class)->flush();

            return $this->json('GET', '/api/v1'.$uri, [], ['Authorization' => 'Bearer '.$token]);
        };
        $call('/movements/'.$movement->id)->assertNotFound();
        $call('/movements')->assertOk()->assertJsonMissing(['reason' => 'MARKER-MOVE-REASON']);
        $this->assertNotNull(Movement::query()->withoutGlobalScopes()->find($movement->id));
    }

    public function test_approver_notices_go_only_to_holders_whose_scope_covers_the_record(): void
    {
        $theirs = $this->inService('Their laptop', $this->b);
        $c = $this->structure($this->team, 'C');
        $inScope = $this->member($this->team, Role::AssetManager, (int) $this->b['department']->id);
        $outOfScope = $this->member($this->team, Role::AssetManager, (int) $this->a['department']->id);
        $companyWide = $this->member($this->team, Role::AssetManager);
        Notification::fake();

        $this->inOrg(fn () => app(Movements::class)->request($this->admin, [(int) $theirs->id], ['location_id' => $c['location']->id], 'Move it', now()->toDateString()));

        $told = fn (User $u): bool => Notification::sent($u, SupportNotice::class)->isNotEmpty();
        $this->assertTrue($told($inScope), 'the approver for the department is told');
        $this->assertTrue($told($companyWide), 'a company-wide approver is told');
        $this->assertFalse($told($outOfScope), 'an approver for another department is not told of a record they cannot open');
        $this->assertNotNull(Permission::MovementsApprove);
    }
}
