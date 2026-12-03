<?php

namespace Tests\Feature\Condition;

use App\Enums\AssetCondition;
use App\Enums\Role;
use App\Models\ConditionAssessment;
use App\Models\ConditionPhoto;
use App\Services\Condition\Conditions;
use App\Services\Register\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

class ConditionHttpTest extends TestCase
{
    use BuildsLife;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLife();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownLife();
        parent::tearDown();
    }

    public function test_an_assessment_through_the_form_and_the_lists_it_feeds(): void
    {
        $asset = $this->inService(['condition' => 'good']);

        $this->actingAs($this->requester)->get('/conditions/assets/'.$asset->id)->assertOk()->assertSee('What did you find?')->assertSee('This asset has not been assessed yet');
        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'beyond_repair', 'notes' => 'Cracked frame'])->assertRedirect('/conditions/assets/'.$asset->id);

        $this->assertSame(AssetCondition::BeyondRepair, $asset->fresh()->condition);
        $this->actingAs($this->requester)->get('/conditions/assets/'.$asset->id)->assertOk()->assertSee('Cracked frame')->assertSee('Dropped');
        $this->actingAs($this->auditor)->get('/conditions?view=deteriorated')->assertOk()->assertSee($asset->asset_number);
        $this->actingAs($this->auditor)->get('/conditions?view=recent')->assertOk()->assertSee('Cracked frame');
        $this->actingAs($this->auditor)->get('/conditions')->assertOk()->assertSee('Nothing is due')->assertSee('Beyond economical repair');
        $this->actingAs($this->auditor)->get('/assets/'.$asset->id)->assertOk()->assertSee('Last assessed')->assertSee('Last verified');
    }

    public function test_bad_input_is_explained_and_nothing_is_written(): void
    {
        $asset = $this->inService();

        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'sparkling'])->assertSessionHasErrors('condition');
        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'good', 'assessed_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('condition');
        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'good', 'photos' => [UploadedFile::fake()->createWithContent('a.jpg', 'nope')]])->assertSessionHasErrors('condition');
        $this->assertSame(0, $this->in(fn () => ConditionAssessment::query()->count()));
    }

    public function test_who_may_open_what(): void
    {
        $asset = $this->inService();
        $confined = $this->member($this->team, Role::DepartmentManager, $this->other['department']->id);

        $this->actingAs($this->auditor)->get('/conditions/assets/'.$asset->id)->assertForbidden();
        $this->actingAs($this->auditor)->post('/conditions/assets/'.$asset->id, ['condition' => 'good'])->assertForbidden();
        $this->actingAs($this->auditor)->get('/conditions-settings')->assertForbidden();
        $this->actingAs($confined)->get('/conditions/assets/'.$asset->id)->assertForbidden();
        $this->actingAs($this->requester)->get('/conditions-settings')->assertOk()->assertSee('The scale, best to worst');
        $this->actingAs($this->finance)->get('/conditions')->assertOk();
    }

    public function test_photographs_are_shown_only_to_people_who_may_see_the_asset_and_never_across_companies(): void
    {
        [$team2] = $this->company('Other Ltd');
        $outsider = $this->member($team2, Role::SystemAdministrator);
        $asset = $this->inService();
        $assessment = $this->in(fn () => app(Conditions::class)->assess($this->requester, $asset, AssetCondition::Fair, null, null, [UploadedFile::fake()->image('p.jpg', 30, 30)]));
        $photo = $this->in(fn () => ConditionPhoto::query()->where('assessment_id', $assessment->id)->firstOrFail());

        // Within one test the web guard keeps the person of the previous request, which a real request never does: forget it between people.
        $this->actingAs($outsider)->get('/conditions/photos/'.$photo->id)->assertNotFound();
        app('auth')->forgetGuards();
        $response = $this->actingAs($this->auditor)->get('/conditions/photos/'.$photo->id)->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->actingAs($this->requester)->get('/conditions/assets/'.$asset->id)->assertOk()->assertSee('/conditions/photos/'.$photo->id);
    }

    public function test_the_settings_are_saved_and_a_refusal_is_explained(): void
    {
        $category = $this->structure['category'];
        $all = array_map(fn (AssetCondition $c) => $c->value, AssetCondition::cases());

        $this->actingAs($this->requester)->put('/conditions-settings', [
            'enabled' => $all, 'labels' => ['poor' => 'Needs work'], 'deterioration_steps' => 1, 'default_assessment_months' => 6, 'stale_verification_months' => 9,
            'disposal_needs_finance' => '', 'category_months' => [$category->id => 3],
        ])->assertRedirect();

        $settings = $this->in(fn () => app(Settings::class)->current());
        $this->assertSame(1, $settings->deterioration_steps);
        $this->assertSame(6, $settings->default_assessment_months);
        $this->assertSame(9, $settings->stale_verification_months);
        $this->assertFalse($settings->disposal_needs_finance);
        $this->assertSame(3, $category->fresh()->assessment_interval_months);
        $this->actingAs($this->requester)->get('/conditions-settings')->assertOk()->assertSee('Needs work');

        $this->actingAs($this->requester)->put('/conditions-settings', ['deterioration_steps' => 2, 'default_assessment_months' => 12, 'stale_verification_months' => 12])->assertSessionHasErrors('settings');
        $this->actingAs($this->requester)->put('/conditions-settings', ['enabled' => $all, 'deterioration_steps' => 20, 'default_assessment_months' => 12, 'stale_verification_months' => 12])->assertSessionHasErrors('deterioration_steps');
    }
}
