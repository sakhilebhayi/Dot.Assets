<?php

namespace Tests\Feature\Condition;

use App\Enums\AssetCondition;
use App\Models\AuditEntry;
use App\Models\ConditionAssessment;
use App\Models\VerificationPhoto;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Services\Condition\Conditions;
use App\Services\Condition\ConditionScale;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

/** P10, closing two P5 deferrals: grades of the organisation's own (custom condition values), and photographs on the asset's own page. */
class ConditionGradesAndPhotosTest extends TestCase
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

    private function settings(array $grades, array $extra = []): array
    {
        return array_merge([
            'enabled' => array_map(fn (AssetCondition $c) => $c->value, AssetCondition::cases()), 'deterioration_steps' => 2, 'default_assessment_months' => 12, 'stale_verification_months' => 12,
            'disposal_needs_finance' => '1', 'grades' => $grades,
        ], $extra);
    }

    public function test_an_organisation_names_its_own_grades_and_each_is_audited(): void
    {
        $this->actingAs($this->requester)->put('/conditions-settings', $this->settings([['label' => 'Serviceable', 'base' => 'fair'], ['label' => 'Needs a part', 'base' => 'poor'], ['label' => '', 'base' => '']]))->assertRedirect();

        $grades = $this->in(fn () => app(ConditionScale::class)->grades());
        $this->assertSame([['key' => 'serviceable', 'label' => 'Serviceable', 'base' => 'fair'], ['key' => 'needs-a-part', 'label' => 'Needs a part', 'base' => 'poor']], $grades);
        $this->assertTrue($this->in(fn () => AuditEntry::query()->where('action', 'settings.register.updated')->get()->contains(fn ($e) => str_contains((string) $e->after, 'Serviceable'))));
        $this->actingAs($this->requester)->get('/conditions-settings')->assertOk()->assertSee('Your own grades')->assertSee('Serviceable');
    }

    public function test_a_grade_cannot_reuse_a_condition_name_its_own_name_or_count_as_a_condition_that_is_off(): void
    {
        foreach ([
            [['label' => 'Good', 'base' => 'fair']],
            [['label' => 'Fine', 'base' => 'fair'], ['label' => 'fine', 'base' => 'poor']],
            [['label' => 'Fine', 'base' => 'sparkling']],
            [['label' => '!!!', 'base' => 'fair']],
            array_map(fn ($i) => ['label' => 'G'.$i, 'base' => 'fair'], range(1, 7)),
        ] as $bad) {
            $this->actingAs($this->requester)->put('/conditions-settings', $this->settings($bad))->assertSessionHasErrors();
        }

        $this->assertSame([], $this->in(fn () => app(ConditionScale::class)->grades()));

        $without = array_diff(array_map(fn (AssetCondition $c) => $c->value, AssetCondition::cases()), ['obsolete']);
        $this->actingAs($this->requester)->put('/conditions-settings', $this->settings([['label' => 'Old kit', 'base' => 'obsolete']], ['enabled' => array_values($without)]))->assertSessionHasErrors('settings');
    }

    public function test_an_assessment_with_a_grade_records_the_condition_it_counts_as_and_keeps_the_name(): void
    {
        $asset = $this->inService(['condition' => 'good']);
        $this->actingAs($this->requester)->put('/conditions-settings', $this->settings([['label' => 'Serviceable', 'base' => 'fair']]))->assertRedirect();

        $this->actingAs($this->requester)->get('/conditions/assets/'.$asset->id)->assertOk()->assertSee('Serviceable (counts as fair)');
        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'grade:serviceable', 'notes' => 'Works, worn'])->assertRedirect();

        $assessment = $this->in(fn () => ConditionAssessment::query()->firstOrFail());
        $this->assertSame('Serviceable', $assessment->grade);
        $this->assertSame(AssetCondition::Fair, $assessment->condition);
        $this->assertSame(AssetCondition::Fair, $asset->fresh()->condition);
        $this->actingAs($this->requester)->get('/assets/'.$asset->id)->assertOk()->assertSee('Serviceable');
        $this->actingAs($this->requester)->get('/conditions/assets/'.$asset->id)->assertOk()->assertSee('counts as fair');
        $this->assertTrue($this->in(fn () => AuditEntry::query()->where('action', 'condition.assessed')->get()->contains(fn ($e) => str_contains((string) $e->after, 'Serviceable'))));

        // A grade that no longer exists is refused like any unknown condition.
        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'grade:ghost'])->assertSessionHasErrors('condition');
        $this->actingAs($this->requester)->post('/conditions/assets/'.$asset->id, ['condition' => 'sparkling'])->assertSessionHasErrors('condition');
    }

    public function test_leaving_the_grades_out_of_a_save_keeps_them(): void
    {
        $this->actingAs($this->requester)->put('/conditions-settings', $this->settings([['label' => 'Serviceable', 'base' => 'fair']]))->assertRedirect();
        $without = $this->settings([]);
        unset($without['grades']);
        $this->actingAs($this->requester)->put('/conditions-settings', $without)->assertRedirect();

        $this->assertCount(1, $this->in(fn () => app(ConditionScale::class)->grades()));
    }

    public function test_the_asset_page_lists_condition_photographs_and_scan_photographs_the_person_may_open(): void
    {
        $asset = $this->inService();
        $assessment = $this->in(fn () => app(Conditions::class)->assess($this->requester, $asset, AssetCondition::Fair, null, null, [UploadedFile::fake()->image('p.jpg', 30, 30)]));

        $this->actingAs($this->auditor)->get('/assets/'.$asset->id)->assertOk()->assertSee('Condition photograph')->assertDontSee('Scan photograph');

        // A scan photograph: the record, its project and a stored file.
        $project = $this->in(fn () => VerificationProject::query()->forceCreate([
            'name' => 'Annual count', 'status' => 'active', 'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'created_by' => $this->requester->id, 'organisation_id' => $this->team->id,
        ]));
        $record = $this->in(fn () => VerificationRecord::query()->create([
            'project_id' => $project->id, 'asset_id' => $asset->id, 'scanned_code' => 'X', 'outcome' => 'present', 'is_current' => true, 'verified_by' => $this->requester->id,
            'verified_at' => now(), 'received_at' => now(), 'device_id' => 'd', 'idempotency_key' => 'k1',
        ]));
        Storage::disk('local')->put('verification/1/p.jpg', 'jpegbytes');
        $this->in(fn () => VerificationPhoto::query()->create(['record_id' => $record->id, 'path' => 'verification/1/p.jpg', 'mime' => 'image/jpeg', 'size_bytes' => 9, 'sha256' => str_repeat('b', 64), 'uploaded_by' => $this->requester->id]));

        $page = $this->actingAs($this->requester)->get('/assets/'.$asset->id)->assertOk()->assertSee('Scan photograph')->assertSee('Annual count');
        preg_match('#href="([^"]*verification/photos/[^"]*)"#', $page->getContent(), $m);
        $this->assertStringContainsString('signature=', html_entity_decode($m[1] ?? ''));
        $this->assertNotNull($assessment);
        $this->assertSame(CurrentOrganisation::id() ?? $this->team->id, $this->team->id);
    }
}
