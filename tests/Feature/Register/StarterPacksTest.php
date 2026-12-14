<?php

namespace Tests\Feature\Register;

use App\Enums\Role;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\MaintenancePlan;
use App\Support\CurrentOrganisation;
use App\Support\StarterPacks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class StarterPacksTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_every_pack_is_well_formed(): void
    {
        $this->assertGreaterThanOrEqual(5, count(StarterPacks::all()));

        foreach (StarterPacks::all() as $key => $pack) {
            $codes = array_column($pack['categories'], 'code');
            $this->assertSame($codes, array_unique($codes), $key.': duplicate category codes');

            foreach ($pack['categories'] as $category) {
                $this->assertMatchesRegularExpression('/^[A-Z]{2,8}$/', $category['code']);
                $this->assertGreaterThanOrEqual(12, $category['useful_life_months']);
                $this->assertLessThanOrEqual(1200, $category['useful_life_months']);
                $this->assertNotSame('', $category['asset_class']);
            }

            foreach ($pack['plans'] as $plan) {
                $this->assertContains($plan['category'], $codes, $key.': a plan names a category the pack does not add');
                $this->assertGreaterThanOrEqual(1, $plan['interval_days']);
                $this->assertLessThanOrEqual(3650, $plan['interval_days']);
            }

            $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', json_encode($pack));
        }
    }

    public function test_an_administrator_adds_a_pack_with_its_plans_and_every_row_is_audited(): void
    {
        [$team, $owner] = $this->company();
        $this->actingAs($owner)->get('/structure/categories')->assertOk()->assertSee('Start from a starter pack')->assertSee('Add 6 categories');

        $this->actingAs($owner)->post(route('structure.starter-pack', 'office'), ['with_plans' => '1'])
            ->assertRedirect(route('structure.index', 'categories'))->assertSessionHas('status', 'Office pack added: 6 categories and 3 maintenance plans.');

        CurrentOrganisation::run($team->id, function (): void {
            $this->assertSame(6, AssetCategory::query()->count());
            $this->assertSame(36, AssetCategory::query()->where('code', 'COMP')->value('useful_life_months'));
            $plan = MaintenancePlan::query()->where('name', 'Fire extinguisher service')->firstOrFail();
            $this->assertSame(365, $plan->interval_days);
            $this->assertTrue($plan->active);
            $this->assertSame(now()->addDays(365)->toDateString(), $plan->next_due_on->toDateString());
            $this->assertSame(6, AuditEntry::query()->where('action', 'structure.created')->count());
            $this->assertSame(3, AuditEntry::query()->where('action', 'maintenance.plan_created')->count());
        });

        $this->actingAs($owner)->get('/structure/categories')->assertOk()->assertSee('Already added');
    }

    public function test_adding_twice_changes_nothing_and_existing_codes_are_left_alone(): void
    {
        [$team, $owner] = $this->company();
        CurrentOrganisation::run($team->id, fn () => AssetCategory::query()->create(['code' => 'FIRE', 'name' => 'Our extinguishers', 'archived_at' => now()]));

        $this->actingAs($owner)->post(route('structure.starter-pack', 'shop'), ['with_plans' => '1'])->assertSessionHas('status', 'Shop pack added: 5 categories and 3 maintenance plans.');
        $this->actingAs($owner)->post(route('structure.starter-pack', 'shop'), ['with_plans' => '1'])->assertSessionHas('status', 'Nothing to add: you already have everything in the Shop pack.');

        CurrentOrganisation::run($team->id, function (): void {
            $this->assertSame(6, AssetCategory::query()->count());
            $this->assertSame('Our extinguishers', AssetCategory::query()->where('code', 'FIRE')->value('name'));
            $this->assertSame(3, MaintenancePlan::query()->count());
        });
    }

    public function test_plans_are_left_out_when_not_asked_for(): void
    {
        [$team, $owner] = $this->company();
        $this->actingAs($owner)->post(route('structure.starter-pack', 'vehicles'))->assertSessionHas('status', 'Vehicles pack added: 4 categories.');
        $this->assertSame(0, CurrentOrganisation::run($team->id, fn () => MaintenancePlan::query()->count()));
    }

    public function test_a_pack_stays_inside_its_own_company(): void
    {
        [$team, $owner] = $this->company();
        [$other] = $this->company('Other Ltd');
        $this->actingAs($owner)->post(route('structure.starter-pack', 'workshop'), ['with_plans' => '1'])->assertRedirect();

        $this->assertSame(6, CurrentOrganisation::run($team->id, fn () => AssetCategory::query()->count()));
        $this->assertSame(0, CurrentOrganisation::run($other->id, fn () => AssetCategory::query()->count()));
        $this->assertSame(0, CurrentOrganisation::run($other->id, fn () => MaintenancePlan::query()->count()));
    }

    public function test_someone_who_cannot_manage_the_structure_is_refused_and_sees_no_packs(): void
    {
        [$team, $owner] = $this->company();
        $this->actingAs($owner)->get('/structure/categories')->assertOk();
        $viewer = $this->member($team, Role::ReadOnly);

        $this->actingAs($viewer)->post(route('structure.starter-pack', 'office'))->assertForbidden();
        $this->assertSame(0, CurrentOrganisation::run($team->id, fn () => AssetCategory::query()->count()));
    }

    public function test_an_unknown_pack_is_not_found(): void
    {
        [, $owner] = $this->company();
        $this->actingAs($owner)->post('/structure/categories/starter-packs/castle')->assertNotFound();
    }
}
