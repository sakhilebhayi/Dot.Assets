<?php

namespace Tests\Feature\Acceptance;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Models\Asset;
use App\Models\Location;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationRecord;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationReview;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/** UAT scenarios 3 (scan asset) and 4 (verify asset): docs/uat/ACCEPTANCE.md. */
class VerificationScenariosTest extends TestCase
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

    public function test_scenario_03_scan_asset(): void
    {
        $project = $this->project();

        // A verifier scans the barcode on the floor (a phone or a handheld reader sends it). Acceptance: the asset is identified from the code alone, the
        // register's own answers are shown, the scan is stored once even if the device sends it twice (no connection, retry), and a code nobody has is kept
        // as an unregistered finding, never thrown away and never guessed.
        $item = $this->scan($project, $this->assets[0]->barcode, ['location_id' => $this->structure['location']->id, 'condition' => 'good', 'custodian_confirmed' => true]);
        $first = $this->send($this->verifier, [$item]);

        $this->assertSame('recorded', $first[0]['status']);
        $this->assertSame($this->assets[0]->asset_number, $first[0]['asset']['number']);

        $again = $this->send($this->verifier, [$item]);
        $this->assertSame(1, CurrentOrganisation::run($this->team->id, fn () => VerificationRecord::query()->where('project_id', $project->id)->count()), 'the same scan sent twice is one scan');
        $this->assertNotSame('', (string) ($again[0]['status'] ?? ''));

        $unknown = $this->send($this->verifier, [$this->scan($project, 'NO-SUCH-CODE', ['outcome' => 'unregistered'])]);
        $this->assertSame('recorded', $unknown[0]['status']);
        $this->assertTrue(CurrentOrganisation::run($this->team->id, fn () => VerificationDiscrepancy::query()->where('type', DiscrepancyType::Unregistered->value)->exists()));
    }

    public function test_scenario_04_verify_asset(): void
    {
        $project = $this->project();
        $annex = CurrentOrganisation::run($this->team->id, fn () => Location::query()->create(['code' => 'ANNEX', 'name' => 'Annex', 'depth' => 0]));

        // Three of the four assets are scanned; one is in the wrong place. Acceptance: closing the project turns every asset never scanned into a finding;
        // the results cannot be approved while any finding is open; a person who took part cannot approve; an independent supervisor decides each finding
        // (a decision that changes the register goes through the register's one writer with a full trail) and approves; the audit trail stays intact.
        $this->send($this->verifier, [
            $this->scan($project, $this->assets[0]->barcode, ['location_id' => $this->structure['location']->id, 'condition' => 'good', 'custodian_confirmed' => true]),
            $this->scan($project, $this->assets[1]->barcode, ['location_id' => $annex->id, 'condition' => 'good', 'custodian_confirmed' => true]),
            $this->scan($project, $this->assets[2]->barcode, ['location_id' => $this->structure['location']->id, 'condition' => 'good', 'custodian_confirmed' => true]),
        ]);

        CurrentOrganisation::run($this->team->id, function () use ($project, $annex): void {
            $projects = app(VerificationProjects::class);
            $projects->close($this->manager, $project);

            $open = VerificationDiscrepancy::query()->where('project_id', $project->id)->where('status', DiscrepancyStatus::Open->value)->get();
            $types = $open->map(fn ($d) => $d->type->value)->sort()->values()->all();
            $this->assertSame([DiscrepancyType::LocationMismatch->value, DiscrepancyType::NotScanned->value], $types);

            try {
                $projects->review($this->supervisor, $project->refresh(), 'Too early');
                $this->fail('results cannot be approved with findings open');
            } catch (VerificationRefused $e) {
                $this->assertStringContainsString('still open', $e->getMessage());
            }

            $review = app(VerificationReview::class);

            foreach ($open as $finding) {
                $review->decide($this->supervisor, $finding->refresh(), $finding->type === DiscrepancyType::LocationMismatch, 'Checked on site');
            }

            try {
                $projects->review($this->verifier, $project->refresh(), 'I scanned it myself');
                $this->fail('a person who scanned cannot approve the results');
            } catch (ApprovalRefused $e) {
                $this->assertSame('You cannot approve or reject your own verification results. Someone else has to decide it.', $e->getMessage());
            }

            $approved = $projects->review($this->supervisor, $project->refresh(), 'All decided');
            $this->assertTrue($approved->isReviewed());
            $this->assertSame($annex->id, Asset::query()->find($this->assets[1]->id)->location_id, 'the accepted finding moved the asset');
            $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
        });
    }

    /**
     * The rule is about what a person DID, not what their role may do (EA review F1 of the code reviewer): each of the four ways of taking part stops that person from approving
     * the results, and the refusal is the segregation-of-duties one, not a missing right or an open finding. Each case holds the approving right (an administrator or asset manager),
     * so the only thing in the way is the rule itself.
     */
    public function test_nobody_who_took_part_in_a_project_can_approve_its_results_whatever_their_role(): void
    {
        $expected = 'You cannot approve or reject your own verification results. Someone else has to decide it.';
        $scanner = $this->admin;
        $project = $this->project(verifiers: [$scanner->id, $this->otherVerifier->id]);

        $this->send($scanner, [$this->scan($project, $this->assets[0]->barcode, ['location_id' => $this->structure['location']->id, 'condition' => 'good', 'custodian_confirmed' => true])]);

        CurrentOrganisation::run($this->team->id, function () use ($project, $scanner, $expected): void {
            $projects = app(VerificationProjects::class);
            $projects->close($this->manager, $project);

            foreach (VerificationDiscrepancy::query()->where('project_id', $project->id)->get() as $finding) {
                app(VerificationReview::class)->decide($this->supervisor, $finding->refresh(), false, 'Checked');
            }

            // Every way of taking part: opened it (the manager), closed it (the manager), was assigned to it and never scanned, scanned.
            foreach ([['opened or closed it', $this->manager], ['was assigned to it', $this->otherVerifier], ['scanned', $scanner]] as [$how, $person]) {
                try {
                    $projects->review($person, $project->refresh(), 'Trying');
                    $this->fail("someone who {$how} approved the results");
                } catch (ApprovalRefused $e) {
                    $this->assertSame($expected, $e->getMessage(), "someone who {$how}");
                }
            }

            $this->assertFalse($project->refresh()->isReviewed(), 'nobody who took part got through');
            $this->assertTrue($projects->review($this->supervisor, $project->refresh(), 'An outsider decides')->isReviewed());
        });
    }

    public function test_the_scanner_alone_is_refused_even_after_being_taken_off_the_project(): void
    {
        $scanner = $this->admin;
        $project = $this->project(verifiers: [$scanner->id]);
        $this->send($scanner, [$this->scan($project, $this->assets[0]->barcode, ['location_id' => $this->structure['location']->id, 'condition' => 'good', 'custodian_confirmed' => true])]);

        CurrentOrganisation::run($this->team->id, function () use ($project, $scanner): void {
            $projects = app(VerificationProjects::class);
            $projects->close($this->supervisor, $project);

            // The scan on record is enough: this checks the records branch of the rule on its own, with the scanner no longer assigned and not the closer.
            DB::table('verification_project_verifiers')->where('project_id', $project->id)->delete();

            foreach (VerificationDiscrepancy::query()->where('project_id', $project->id)->get() as $finding) {
                app(VerificationReview::class)->decide($this->manager, $finding->refresh(), false, 'Checked');
            }

            $this->expectException(ApprovalRefused::class);
            $projects->review($scanner, $project->refresh(), 'Trying');
        });
    }
}
