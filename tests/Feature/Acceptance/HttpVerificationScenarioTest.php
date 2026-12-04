<?php

namespace Tests\Feature\Acceptance;

use App\Models\VerificationDiscrepancy;
use App\Services\Access\AccessResolver;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationReview;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/** Scenario 4 (verify asset) at its approval step, through the web route: whoever scanned is turned away with the segregation message, an outsider approves (EA review F3). */
class HttpVerificationScenarioTest extends TestCase
{
    use BuildsVerification;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVerification();
    }

    protected function tearDown(): void
    {
        $this->tearDownVerification();
        parent::tearDown();
    }

    public function test_the_scanner_cannot_approve_the_results_on_the_page_but_an_outsider_can(): void
    {
        $scanner = $this->admin;
        $project = $this->project(verifiers: [$scanner->id]);
        $this->send($scanner, [$this->scan($project, $this->assets[0]->barcode, ['location_id' => $this->structure['location']->id, 'condition' => 'good', 'custodian_confirmed' => true])]);

        CurrentOrganisation::run($this->team->id, function () use ($project): void {
            app(VerificationProjects::class)->close($this->manager, $project);

            foreach (VerificationDiscrepancy::query()->where('project_id', $project->id)->get() as $finding) {
                app(VerificationReview::class)->decide($this->supervisor, $finding->refresh(), false, 'Checked');
            }
        });

        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();
        $this->actingAs($scanner)->post(route('verification.review', $project), ['note' => 'Mine'])
            ->assertSessionHasErrors(['review' => 'You cannot approve or reject your own verification results. Someone else has to decide it.']);
        $this->assertFalse(CurrentOrganisation::run($this->team->id, fn () => $project->fresh()->isReviewed()));

        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();
        $this->actingAs($this->supervisor)->post(route('verification.review', $project), ['note' => 'Outsider'])->assertSessionHas('status');
        $this->assertTrue(CurrentOrganisation::run($this->team->id, fn () => $project->fresh()->isReviewed()));
    }
}
