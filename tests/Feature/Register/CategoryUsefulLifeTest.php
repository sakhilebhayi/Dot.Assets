<?php

namespace Tests\Feature\Register;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/**
 * T7 (connected template library QA) F7: a category's useful life is "used as the default for new assets of this category", as the category form says. A new
 * asset registered with the box left empty takes its category's life; a life typed in wins; an edit never fills it in.
 */
class CategoryUsefulLifeTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function asset(int $categoryId, array $overrides = []): array
    {
        return $overrides + [
            'description' => 'Dell laptop', 'category_id' => $categoryId, 'depreciation_method' => 'none', 'useful_life_months' => '',
            'status' => 'active', 'condition' => 'new', 'ownership' => 'owned', 'lifecycle' => 'in_service',
        ];
    }

    private function category(int $teamId, ?int $life): AssetCategory
    {
        return CurrentOrganisation::run($teamId, fn () => AssetCategory::query()->create(['code' => 'COMP', 'name' => 'Computers and laptops', 'useful_life_months' => $life]));
    }

    private function onlyAsset(int $teamId): Asset
    {
        return CurrentOrganisation::run($teamId, fn () => Asset::query()->sole());
    }

    public function test_a_new_asset_left_without_a_life_takes_its_categorys(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, 36);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id))->assertSessionHasNoErrors();

        $this->assertSame(36, $this->onlyAsset($team->id)->useful_life_months);
    }

    public function test_straight_line_with_the_box_empty_uses_the_categorys_life_instead_of_refusing(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, 36);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id, ['depreciation_method' => 'straight_line']))->assertSessionHasNoErrors();

        $this->assertSame(36, $this->onlyAsset($team->id)->useful_life_months);
    }

    public function test_a_life_typed_in_wins_over_the_categorys(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, 36);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id, ['useful_life_months' => '48']))->assertSessionHasNoErrors();

        $this->assertSame(48, $this->onlyAsset($team->id)->useful_life_months);
    }

    public function test_a_category_without_a_life_leaves_it_empty_and_straight_line_still_asks_for_one(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, null);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id))->assertSessionHasNoErrors();
        $this->assertNull($this->onlyAsset($team->id)->useful_life_months);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id, ['description' => 'Second', 'depreciation_method' => 'straight_line']))
            ->assertSessionHasErrors('useful_life_months');
    }

    public function test_an_edit_does_not_fill_in_the_categorys_life(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, null);
        $this->actingAs($manager)->post('/assets', $this->asset($category->id))->assertSessionHasNoErrors();
        $asset = $this->onlyAsset($team->id);
        CurrentOrganisation::run($team->id, fn () => $category->update(['useful_life_months' => 36]));

        $fields = $this->asset($category->id, ['description' => 'Dell laptop, renamed']);
        unset($fields['lifecycle']);
        $this->actingAs($manager)->put('/assets/'.$asset->id, $fields);

        $this->assertNull($this->onlyAsset($team->id)->useful_life_months);
    }

    public function test_the_register_form_says_an_empty_life_comes_from_the_category_and_the_edit_form_does_not(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, 36);
        $hint = 'Left empty, the asset takes its category&#039;s useful life.';

        $this->actingAs($manager)->get('/assets/new')->assertOk()->assertSee($hint, false);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id))->assertSessionHasNoErrors();
        $this->actingAs($manager)->get('/assets/'.$this->onlyAsset($team->id)->id.'/edit')->assertOk()->assertDontSee($hint, false);
    }

    public function test_another_companys_category_never_supplies_a_life(): void
    {
        [$team] = $this->company();
        [$other] = $this->company('Other Ltd');
        $manager = $this->member($team, Role::AssetManager);
        $theirs = $this->category($other->id, 36);

        $this->actingAs($manager)->post('/assets', $this->asset($theirs->id))->assertSessionHasErrors('category_id');

        $this->assertSame(0, CurrentOrganisation::run($team->id, fn () => Asset::query()->count()));
    }

    public function test_the_asset_page_shows_its_useful_life(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $category = $this->category($team->id, 36);

        $this->actingAs($manager)->post('/assets', $this->asset($category->id))->assertSessionHasNoErrors();
        $asset = $this->onlyAsset($team->id);

        $this->actingAs($manager)->get('/assets/'.$asset->id)->assertOk()
            ->assertSeeInOrder(['Useful life', '36 months (3 years)']);

        CurrentOrganisation::run($team->id, fn () => $asset->forceFill(['useful_life_months' => 18])->save());
        $this->actingAs($manager)->get('/assets/'.$asset->id)->assertSeeInOrder(['Useful life', '18 months']);

        CurrentOrganisation::run($team->id, fn () => $asset->forceFill(['useful_life_months' => null])->save());
        $this->actingAs($manager)->get('/assets/'.$asset->id)->assertSeeInOrder(['Useful life', 'Not recorded']);
    }
}
