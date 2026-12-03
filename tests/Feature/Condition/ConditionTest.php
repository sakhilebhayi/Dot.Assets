<?php

namespace Tests\Feature\Condition;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetChange;
use App\Models\ConditionAssessment;
use App\Models\ConditionPhoto;
use App\Models\VerificationRecord;
use App\Services\Condition\ConditionRefused;
use App\Services\Condition\Conditions;
use App\Services\Condition\ConditionScale;
use App\Services\Quality\DataQuality;
use App\Services\Register\Settings;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationSync;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

class ConditionTest extends TestCase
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
        Carbon::setTestNow();
        $this->tearDownLife();
        parent::tearDown();
    }

    private function svc(): Conditions
    {
        return app(Conditions::class);
    }

    private function assess(Asset $asset, AssetCondition $condition, ?string $on = null, ?string $notes = null, array $photos = []): ConditionAssessment
    {
        return $this->in(fn () => $this->svc()->assess($this->requester, $asset, $condition, $notes, $on, $photos));
    }

    public function test_the_grades_run_from_best_to_worst(): void
    {
        $ranks = collect(AssetCondition::cases())->map(fn (AssetCondition $c) => $c->rank())->all();

        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8], $ranks);
        $this->assertSame('Beyond economical repair', AssetCondition::BeyondRepair->label());
    }

    public function test_an_assessment_updates_the_asset_through_the_register_writer_and_keeps_the_history(): void
    {
        $asset = $this->inService(['condition' => 'good']);

        $first = $this->assess($asset, AssetCondition::Fair, null, 'Scuffed casing');

        $this->assertSame(AssetCondition::Fair, $asset->fresh()->condition);
        $this->assertSame(now()->toDateString(), $asset->fresh()->last_assessed_on->toDateString());
        $this->assertSame(AssetCondition::Good, $first->previous_condition);
        $row = $this->in(fn () => AssetChange::query()->where('asset_id', $asset->id)->where('field', 'condition')->where('source', 'assessment:'.$first->id)->firstOrFail());
        $this->assertSame('good', $row->previous_value);
        $this->assertSame('fair', $row->new_value);
        $this->assertSame($this->requester->id, $row->user_id);
        $this->assertSame('Scuffed casing', $row->reason);
    }

    public function test_a_drop_of_the_set_number_of_steps_is_flagged_and_a_smaller_one_is_not(): void
    {
        $asset = $this->inService(['condition' => 'good']);

        $small = $this->assess($asset, AssetCondition::Fair);
        $this->assertFalse($small->deteriorated, 'one step down');

        $big = $this->assess($asset->fresh(), AssetCondition::Damaged);
        $this->assertTrue($big->deteriorated, 'fair to damaged is two steps');

        $better = $this->assess($asset->fresh(), AssetCondition::Good);
        $this->assertFalse($better->deteriorated);
        $this->assertSame(0, $this->in(fn () => $this->svc()->deteriorated()->count()), 'the newest assessment is not a drop');

        $this->assess($asset->fresh(), AssetCondition::BeyondRepair);
        $this->assertSame(1, $this->in(fn () => $this->svc()->deteriorated()->count()));
    }

    public function test_the_flag_can_be_switched_off_or_made_stricter(): void
    {
        $asset = $this->inService(['condition' => 'good']);
        $this->in(fn () => app(ConditionScale::class)->configure($this->admin, ['deterioration_steps' => 1]));
        $this->assertTrue($this->assess($asset, AssetCondition::Fair)->deteriorated);

        $this->in(fn () => app(ConditionScale::class)->configure($this->admin, ['deterioration_steps' => 0]));
        $this->assertFalse($this->assess($asset->fresh(), AssetCondition::Missing)->deteriorated);
    }

    public function test_a_late_entry_for_an_earlier_day_is_kept_but_does_not_change_the_asset(): void
    {
        Carbon::setTestNow('2026-05-20 10:00:00');
        $asset = $this->inService(['condition' => 'good']);

        $this->assess($asset, AssetCondition::Poor, '2026-05-10');
        $this->assertSame(AssetCondition::Poor, $asset->fresh()->condition);

        $late = $this->assess($asset->fresh(), AssetCondition::New, '2026-04-01');

        $this->assertSame(AssetCondition::Poor, $asset->fresh()->condition, 'the newer assessment stands');
        $this->assertSame('2026-05-10', $asset->fresh()->last_assessed_on->toDateString());
        $this->assertSame(2, $this->in(fn () => ConditionAssessment::query()->where('asset_id', $asset->id)->count()));
        $this->assertFalse($late->deteriorated);
    }

    public function test_an_assessment_cannot_be_dated_in_the_future_or_made_on_a_disposed_asset(): void
    {
        $asset = $this->inService();

        try {
            $this->assess($asset, AssetCondition::Good, now()->addDay()->toDateString());
            $this->fail('future');
        } catch (ConditionRefused $e) {
            $this->assertStringContainsString('future', $e->getMessage());
        }

        $this->in(fn () => $asset->forceFill(['archived_at' => now()])->save());
        $this->expectException(ConditionRefused::class);
        $this->assess($asset->fresh(), AssetCondition::Good);
    }

    public function test_only_someone_with_the_right_for_that_asset_can_assess(): void
    {
        $asset = $this->inService();
        $confined = $this->member($this->team, Role::DepartmentManager, $this->other['department']->id);

        $this->expectException(ConditionRefused::class);
        $this->in(fn () => $this->svc()->assess($confined, $asset, AssetCondition::Good));
    }

    public function test_what_is_due_follows_the_category_interval_then_the_default_and_never_includes_the_rest(): void
    {
        Carbon::setTestNow('2026-06-15 09:00:00');
        $yearly = $this->inService();
        $quarterly = $this->inService(['category_id' => $this->in(fn () => AssetCategory::query()->create(['code' => 'VEH', 'name' => 'Vehicles', 'assessment_interval_months' => 3]))->id]);
        $never = $this->inService(['category_id' => $this->in(fn () => AssetCategory::query()->create(['code' => 'FUR', 'name' => 'Furniture', 'assessment_interval_months' => 0]))->id]);
        $fresh = $this->inService();
        $retired = $this->inService();
        $this->in(fn () => $retired->forceFill(['lifecycle' => AssetLifecycle::Retired])->save());

        $this->in(fn () => Asset::query()->whereKey($yearly->id)->toBase()->update(['last_assessed_on' => '2025-06-14']));
        $this->in(fn () => Asset::query()->whereKey($quarterly->id)->toBase()->update(['last_assessed_on' => '2026-03-14']));
        $this->in(fn () => Asset::query()->whereKey($fresh->id)->toBase()->update(['last_assessed_on' => '2026-06-01']));

        $due = $this->in(fn () => $this->svc()->due()->pluck('assets.id')->all());

        $this->assertEqualsCanonicalizing([$yearly->id, $quarterly->id], $due, 'a year ago and three months ago are due; never-on-a-schedule, fresh and retired are not');

        $this->in(fn () => Asset::query()->whereKey($quarterly->id)->toBase()->update(['last_assessed_on' => '2026-03-16']));
        $this->assertNotContains($quarterly->id, $this->in(fn () => $this->svc()->due()->pluck('assets.id')->all()), 'one day short of its interval');
    }

    public function test_an_asset_that_has_never_been_assessed_is_due_and_the_default_can_be_turned_off(): void
    {
        $asset = $this->inService();

        $this->assertContains($asset->id, $this->in(fn () => $this->svc()->due()->pluck('assets.id')->all()));

        $this->in(fn () => app(ConditionScale::class)->configure($this->admin, ['default_assessment_months' => 0]));
        $this->assertNotContains($asset->id, $this->in(fn () => $this->svc()->due()->pluck('assets.id')->all()));
    }

    public function test_the_summary_counts_the_register_by_condition(): void
    {
        $a = $this->inService(['condition' => 'good']);
        $this->inService(['condition' => 'poor']);
        $this->assess($a, AssetCondition::Damaged);

        $summary = $this->in(fn () => $this->svc()->summary());

        $this->assertSame(2, $summary['total']);
        $this->assertSame(1, $summary['by_condition']['damaged']);
        $this->assertSame(1, $summary['by_condition']['poor']);
        $this->assertSame(0, $summary['by_condition']['good']);
        $this->assertSame(1, $summary['never']);
    }

    public function test_the_scale_can_be_renamed_and_a_condition_that_is_in_use_cannot_be_switched_off(): void
    {
        $this->inService(['condition' => 'poor']);
        $scale = app(ConditionScale::class);

        $this->in(fn () => $scale->configure($this->admin, ['labels' => ['poor' => 'Needs work', 'good' => 'Good']]));
        $this->assertSame('Needs work', $this->in(fn () => $scale->label(AssetCondition::Poor)));
        $this->assertSame('Good', $this->in(fn () => $scale->label(AssetCondition::Good)), 'a name equal to the standard one is not stored');

        try {
            $this->in(fn () => $scale->configure($this->admin, ['enabled' => collect(AssetCondition::cases())->reject(fn ($c) => $c === AssetCondition::Poor)->map->value->values()->all()]));
            $this->fail('poor is in use');
        } catch (ConditionRefused $e) {
            $this->assertStringContainsString('Assess them again', $e->getMessage());
        }

        $this->in(fn () => $scale->configure($this->admin, ['enabled' => collect(AssetCondition::cases())->reject(fn ($c) => $c === AssetCondition::Obsolete)->map->value->values()->all()]));
        $this->assertArrayNotHasKey('obsolete', $this->in(fn () => $scale->options()));

        $asset = $this->inService();
        $this->expectException(ConditionRefused::class);
        $this->assess($asset, AssetCondition::Obsolete);
    }

    public function test_the_settings_refuse_numbers_that_make_no_sense_and_an_empty_scale(): void
    {
        $scale = app(ConditionScale::class);

        foreach ([['deterioration_steps' => 9], ['default_assessment_months' => 500], ['stale_verification_months' => 0], ['enabled' => []]] as $bad) {
            try {
                $this->in(fn () => $scale->configure($this->admin, $bad));
                $this->fail('refused: '.json_encode($bad));
            } catch (ConditionRefused) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_photographs_are_cleaned_kept_privately_and_limited(): void
    {
        $asset = $this->inService();
        $photo = UploadedFile::fake()->image('wear.png', 40, 30);

        $assessment = $this->assess($asset, AssetCondition::Fair, null, null, [$photo]);

        $stored = $this->in(fn () => ConditionPhoto::query()->where('assessment_id', $assessment->id)->firstOrFail());
        Storage::disk('local')->assertExists($stored->path);
        $this->assertSame('image/jpeg', $stored->mime);
        $this->assertStringStartsWith("\xFF\xD8", (string) Storage::disk('local')->get($stored->path));

        try {
            $this->assess($asset->fresh(), AssetCondition::Fair, null, null, [UploadedFile::fake()->createWithContent('x.jpg', 'not a picture')]);
            $this->fail('not a picture');
        } catch (ConditionRefused $e) {
            $this->assertStringContainsString('JPEG, PNG or WebP', $e->getMessage());
        }

        $this->assertSame(1, $this->in(fn () => ConditionAssessment::query()->count()), 'a bad photograph refuses the whole assessment');

        $this->expectException(ConditionRefused::class);
        $this->assess($asset->fresh(), AssetCondition::Fair, null, null, array_fill(0, 5, $photo));
    }

    public function test_last_verified_follows_the_newest_present_scan_and_feeds_the_stale_check(): void
    {
        Carbon::setTestNow('2026-06-15 09:00:00');
        [$seen, $old] = [$this->inService(), $this->inService()];
        $this->assertNull($seen->last_verified_at);

        $project = $this->in(function () {
            $projects = app(VerificationProjects::class);
            $project = $projects->create($this->admin, ['name' => 'Count', 'period_start' => now()->toDateString(), 'period_end' => now()->addDays(5)->toDateString()]);
            $projects->setVerifiers($this->admin, $project, [$this->admin->id]);
            $projects->activate($this->admin, $project);

            return $project;
        });

        $send = fn ($asset, string $when, string $key) => $this->in(fn () => app(VerificationSync::class)->submit($this->admin, 'dev', [[
            'key' => $key, 'project_id' => $project->id, 'code' => $asset->asset_number, 'outcome' => 'present', 'verified_at' => $when,
        ]]));

        $send($seen, '2026-06-14T08:00:00Z', 'k1'.str_repeat('a', 20));
        $send($old, '2025-01-10T08:00:00Z', 'k2'.str_repeat('b', 20));
        $send($seen, '2026-06-10T08:00:00Z', 'k3'.str_repeat('c', 20));

        $this->assertSame('2026-06-14 08:00:00', $seen->fresh()->last_verified_at->utc()->format('Y-m-d H:i:s'), 'a later-arriving older scan does not move it back');
        $this->assertSame(2, $this->in(fn () => VerificationRecord::query()->where('asset_id', $seen->id)->count()));

        $report = $this->in(fn () => app(DataQuality::class)->run());
        $stale = collect($report['checks'])->firstWhere('key', 'stale_verification');
        $verification = collect($report['components'])->firstWhere('key', 'verification');

        $this->assertSame(1, $stale['count'], 'the asset last seen in January 2025 is stale');
        $this->assertSame([$old->asset_number], array_column($stale['examples'], 'number'));
        $this->assertSame(50, $verification['percent']);
    }

    public function test_the_verification_part_of_data_quality_is_not_measured_until_something_was_scanned(): void
    {
        $this->inService();

        $verification = collect($this->in(fn () => app(DataQuality::class)->run())['components'])->firstWhere('key', 'verification');

        $this->assertNull($verification['percent']);
        $this->assertNull(collect($this->in(fn () => app(DataQuality::class)->run())['checks'])->firstWhere('key', 'stale_verification'));
    }

    public function test_each_organisations_settings_are_its_own(): void
    {
        [$team2] = $this->company('Other Ltd');

        $this->in(fn () => app(ConditionScale::class)->configure($this->admin, ['deterioration_steps' => 5]));
        CurrentOrganisation::run($team2->id, fn () => $this->assertSame(2, app(Settings::class)->current()->deterioration_steps));
        $this->assertSame(5, $this->in(fn () => app(Settings::class)->current()->deterioration_steps));
    }
}
