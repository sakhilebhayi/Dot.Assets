<?php

namespace Tests\Feature\Acceptance;

use App\Enums\IncidentStatus;
use App\Enums\ReleaseStatus;
use App\Enums\ReviewStatus;
use App\Enums\SupportStatus;
use App\Enums\TimesheetActivity;
use App\Enums\TimesheetStatus;
use App\Enums\UatResult;
use App\Models\AuditEntry;
use App\Services\Audit\AuditLog;
use App\Services\Governance\ChangeRequests;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\QuarterlyReviews;
use App\Services\Governance\ReleaseGate;
use App\Services\Governance\Releases;
use App\Services\Governance\SatisfactionRatings;
use App\Services\Governance\Timesheets;
use App\Services\Support\Incidents;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportEvaluator;
use App\Services\Support\SupportRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * UAT scenarios 10 to 20 (docs/uat/ACCEPTANCE.md, spec section 51): reports, support, service levels, change, release, audit, the quarterly review and
 * timesheets. Every one runs through the application's own services and pages, as the role that would do it, and ends in its acceptance criteria.
 */
class ServiceScenariosTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    private function calls(): SupportCalls
    {
        return app(SupportCalls::class);
    }

    public function test_scenario_10_generate_report(): void
    {
        $this->asset('Core switch');

        // Acceptance: a person opens a report from the catalogue, sees the real rows of their own company, can filter, print and export it (the export
        // leaves an audit entry), and a report they may not run is not found.
        $this->actingAs($this->assetManager)->get(route('reports.show', 'assets'))->assertOk()->assertSee('Core switch');
        $this->actingAs($this->assetManager)->get(route('reports.print', 'assets'))->assertOk()->assertSee('Core switch');
        $csv = $this->actingAs($this->admin)->get(route('reports.export', ['report' => 'assets', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Core switch', $csv);
        $this->actingAs($this->requester)->get(route('reports.show', 'audit'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reports.show', 'nonsense'))->assertNotFound();
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'like', 'report.%')->exists()), 'the export is on the trail');
    }

    public function test_scenario_11_create_incident(): void
    {
        $this->at('2026-12-07 10:00');

        // Acceptance: a person logs a call and gets a reference; the service desk declares an incident for it with a severity; the call and the incident are
        // linked both ways; the incident has its own reference and starts open; the requester sees their own call and nobody else's.
        $call = $this->logCall($this->requester, ['title' => 'Network down in finance']);
        $this->assertStringStartsWith('CALL-', $call->reference);
        $this->assertSame(SupportStatus::New, $call->status);

        $incident = $this->inOrg(fn () => app(Incidents::class)->declare($this->desk, 'Network down', 1, 'No one in finance can connect.', 'Finance', [$call->id]));

        $this->assertSame(IncidentStatus::Open, $incident->status);
        $this->assertSame(1, $incident->severity);
        $this->assertNotSame('', $incident->reference);
        $this->assertSame($incident->id, $call->refresh()->incident_id);
        $this->actingAs($this->requester)->get('/support/'.$call->id)->assertOk()->assertSee('Network down in finance');
        $this->actingAs($this->other)->get('/support/'.$call->id)->assertForbidden();
    }

    public function test_scenario_12_escalate_incident(): void
    {
        $this->at('2026-12-07 10:00');
        $call = $this->logCall($this->requester, ['title' => 'Server room alarm']);
        $incident = $this->inOrg(fn () => app(Incidents::class)->declare($this->desk, 'Server room alarm', 2, null, null, [$call->id]));

        // Acceptance: the first line starts work and, needing more skill, escalates WITH A REASON to the second line; the call keeps its reference, its
        // SLA clock keeps running, the escalation is counted and recorded, there is nobody assigned until the second line picks it up, and an escalation
        // without a reason is refused.
        $this->inOrg(fn () => $this->calls()->start($call->refresh(), $this->desk));

        try {
            $this->inOrg(fn () => $this->calls()->escalate($call->refresh(), $this->desk, ' '));
            $this->fail('a reason is required');
        } catch (SupportRefused) {
            $this->assertSame(1, $call->refresh()->line);
        }

        $escalated = $this->inOrg(fn () => $this->calls()->escalate($call->refresh(), $this->desk, 'Needs a technician on site.'));
        $this->assertSame(2, $escalated->line);
        $this->assertSame(SupportStatus::Escalated, $escalated->status);
        $this->assertSame(1, $escalated->escalation_count);
        $this->assertSame($call->reference, $escalated->reference);
        $this->assertNull($escalated->assigned_to);
        $this->assertNotNull($escalated->resolution_due_at, 'the clock was not reset');
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'support.call.escalated')->where('subject_id', $call->id)->where('reason', 'Needs a technician on site.')->exists()), 'the escalation and its reason are on the trail');
        $this->assertSame($incident->id, $escalated->incident_id);
    }

    public function test_scenario_13_resolve_incident(): void
    {
        $this->at('2026-12-07 09:00');
        $call = $this->logCall($this->requester, ['title' => 'Printer jam']);
        $incident = $this->inOrg(fn () => app(Incidents::class)->declare($this->desk, 'Printer jam', 3, null, null, [$call->id]));
        $incidents = app(Incidents::class);

        // Acceptance: the call is fixed and confirmed by the requester; the incident goes open, mitigated, resolved; it cannot be closed before its
        // post-incident review is written; it is closed only once every linked call is finished; the history is kept.
        $this->inOrg(function () use ($call): void {
            $this->calls()->start($call->refresh(), $this->desk);
            $this->calls()->resolve($call->refresh(), $this->desk, 'Cleared the jam.', 'Worn roller');
        });

        $this->inOrg(function () use ($incidents, $incident): void {
            $incidents->transition($incident->refresh(), $this->desk, IncidentStatus::Mitigated, 'Workaround in place');
            $incidents->transition($incident->refresh(), $this->desk, IncidentStatus::Resolved, 'Roller replaced');

            try {
                $incidents->transition($incident->refresh(), $this->desk, IncidentStatus::Closed);
                $this->fail('review first');
            } catch (SupportRefused $e) {
                $this->assertStringContainsString('review', strtolower($e->getMessage()));
            }

            $incidents->completeReview($incident->refresh(), $this->desk, ['summary' => 'A roller wore out.', 'cause' => 'Wear', 'improvements' => 'Service the printers yearly.']);
        });

        $this->inOrg(fn () => $this->calls()->confirm($call->refresh(), $this->requester));
        $closed = $this->inOrg(fn () => $incidents->transition($incident->refresh(), $this->desk, IncidentStatus::Closed, 'Done'));

        $this->assertSame(IncidentStatus::Closed, $closed->status);
        $this->assertNotNull($closed->resolved_at);
        $this->assertNotNull($closed->closed_at);
        $this->assertSame(SupportStatus::Closed, $call->refresh()->status);
    }

    public function test_scenario_14_measure_sla(): void
    {
        Notification::fake();
        $evaluate = fn () => $this->inOrg(fn () => app(SupportEvaluator::class)->run());

        // Acceptance: targets are counted in business hours from the moment the call is logged; a warning comes ONCE before a target, a breach is recorded
        // ONCE after it; and the quarter's figures count the real calls (one met its targets, one missed) with no figure invented.
        $this->at('2026-12-07 08:30');
        $missed = $this->logCall($this->requester, ['title' => 'Missed target']);
        $this->assertNotNull($missed->response_due_at);
        $this->assertNotNull($missed->resolution_due_at);

        $this->at('2026-12-07 11:00');
        $this->assertSame(['warnings' => 1, 'breaches' => 0, 'closed' => 0], $evaluate());
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $evaluate(), 'a warning is raised once');

        $this->at('2026-12-07 11:31');
        $this->assertSame(['warnings' => 0, 'breaches' => 1, 'closed' => 0], $evaluate(), 'the response target is missed');
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $evaluate(), 'a breach is recorded once');
        $this->assertNotNull($missed->refresh()->response_breached_at);

        // The quarter of September: two real calls, one inside its targets.
        $this->at('2026-09-14 09:00');
        $met = $this->logCall($this->requester, ['title' => 'Quick one']);
        $this->at('2026-09-14 09:10');
        $this->inOrg(function () use ($met): void {
            $this->calls()->assign($met, $this->desk, $this->engineer);
            $this->calls()->start($met->refresh(), $this->engineer);
        });
        $this->at('2026-09-14 11:00');
        $this->inOrg(fn () => $this->calls()->resolve($met->refresh(), $this->engineer, 'Fixed.'));
        $this->at('2026-09-14 10:00');
        $late = $this->logCall($this->other, ['title' => 'Slow one']);
        $this->at('2026-09-22 10:00');
        $this->inOrg(function () use ($late): void {
            $this->calls()->assign($late, $this->desk, $this->engineer);
            $this->calls()->start($late->refresh(), $this->engineer);
            $this->calls()->resolve($late->refresh(), $this->engineer, 'Fixed late.');
        });
        $this->at('2026-12-07 10:00');

        $figures = $this->inOrg(fn () => app(QuarterlyReviews::class)->compute(2026, 3));
        $this->assertSame(2, $figures['service']['measured']);
        $this->assertEquals(50, $figures['service']['resolution_percent']);
        $this->assertNull($figures['availability']['percent'], 'no heartbeat, no availability claimed');
    }

    public function test_scenario_15_create_rfc(): void
    {
        $asset = $this->asset('Core switch');

        // Acceptance: a change request names what changes, its risk and impact, its back-out and test plans and its window, is numbered, lists the assets it
        // touches, is a draft until submitted, and an incomplete one cannot be submitted.
        $change = $this->change($this->engineer, $asset);
        $this->assertNotSame('', $change->reference);
        $this->assertStringContainsString('Replace the core switch', $change->title);
        $this->assertSame(1, $this->inOrg(fn () => $change->assets()->count()));
        $this->actingAs($this->engineer)->get('/changes/'.$change->id)->assertOk()->assertSee('Replace the core switch');

        $empty = $this->change($this->engineer, $asset, ['backout_plan' => '']);

        try {
            $this->inOrg(fn () => app(ChangeRequests::class)->submit($empty, $this->engineer));
            $this->fail('a change with no back-out plan cannot be submitted');
        } catch (GovernanceRefused $e) {
            $this->assertStringContainsString('undo', strtolower($e->getMessage()));
        }
    }

    public function test_scenario_16_perform_uat(): void
    {
        $releases = app(Releases::class);
        $release = $this->inOrg(function () use ($releases) {
            $release = $releases->create($this->consultant, 'December release', '2.0', null, '2026-12-20');
            $releases->attach($release, $this->approvedChange(), $this->consultant);
            $releases->addCase($release, $this->consultant, 'Open the register', 'Open /assets.', 'The register opens.', true, null);

            return $release->refresh();
        });

        // Acceptance: a release cannot go to testing without tests; each test is run by someone, with a result and notes; only the LAST run of a test
        // counts; a failed required test blocks the release and the reason is named; passing it clears the gate.
        $this->inOrg(function () use ($releases, $release): void {
            $releases->transition($release, $this->consultant, ReleaseStatus::InUat);
            $case = $release->cases()->firstOrFail();
            $releases->run($case, $this->engineer, UatResult::Fail, 'It did not open.');
            $gate = app(ReleaseGate::class)->check($release->refresh());
            $this->assertFalse($gate['met']);
            $this->assertStringContainsString('fail', strtolower(implode(' ', $gate['unmet'])));

            $releases->run($case->refresh(), $this->engineer, UatResult::Pass, 'Opens now.');
            $this->assertTrue(app(ReleaseGate::class)->check($release->refresh())['met']);
        });
    }

    public function test_scenario_17_approve_deployment(): void
    {
        $releases = app(Releases::class);
        $release = $this->inOrg(function () use ($releases) {
            $release = $releases->create($this->consultant, 'December release', '2.0', null, '2026-12-20');
            $releases->attach($release, $this->approvedChange(), $this->consultant);
            $releases->addCase($release, $this->consultant, 'Open the register', 'Open /assets.', 'The register opens.', true, null);
            $releases->transition($release, $this->consultant, ReleaseStatus::InUat);
            $releases->run($release->cases()->firstOrFail(), $this->engineer, UatResult::Pass, null);

            return $releases->transition($release->refresh(), $this->consultant, ReleaseStatus::Ready);
        });

        // Acceptance: three different people. The release manager and the tester cannot sign off the testing; an executive signs it off; THAT executive cannot
        // also approve deployment; a second executive approves; only then is it deployed. Every step is on the audit trail.
        $this->inOrg(function () use ($releases, $release): void {
            foreach ([$this->consultant, $this->engineer] as $notAllowed) {
                try {
                    $releases->signOff($release->refresh(), $notAllowed);
                    $this->fail('a person involved cannot sign off');
                } catch (GovernanceRefused) {
                    $this->assertNull($release->refresh()->uat_signed_off_by);
                }
            }

            $releases->signOff($release->refresh(), $this->executive);

            try {
                $releases->transition($release->refresh(), $this->executive, ReleaseStatus::Approved);
                $this->fail('a different person approves deployment');
            } catch (GovernanceRefused) {
                $this->assertSame(ReleaseStatus::Ready, $release->refresh()->status);
            }

            $releases->transition($release->refresh(), $this->secondExecutive, ReleaseStatus::Approved);
            $this->assertSame(ReleaseStatus::Deployed, $releases->transition($release->refresh(), $this->secondExecutive, ReleaseStatus::Deployed)->status);
            $this->assertTrue(AuditEntry::query()->where('subject_type', 'release')->where('subject_id', $release->id)->count() >= 3);
        });
    }

    public function test_scenario_18_audit_activity(): void
    {
        $asset = $this->asset('Audited switch');
        $this->logCall($this->requester, ['title' => 'Something to audit']);

        // Acceptance: what people did is on the trail with who, what, when and where; an auditor can read and export it, a requester cannot; the chain
        // verifies; and neither the application nor a direct database statement can change or delete an entry.
        $this->actingAs($this->auditor)->get('/audit')->assertOk()->assertSee('asset.created');
        $this->actingAs($this->auditor)->get('/audit-export')->assertOk();
        $this->actingAs($this->requester)->get('/audit')->assertForbidden();

        $entry = $this->inOrg(fn () => AuditEntry::query()->where('subject_type', 'asset')->where('subject_id', $asset->id)->firstOrFail());
        $this->assertNotNull($entry->actor_id);
        $this->assertNotNull($entry->created_at);
        $this->assertNotNull($entry->source);
        $this->assertTrue($this->inOrg(fn () => app(AuditLog::class)->verify($this->team->id)['ok']));

        try {
            DB::transaction(fn () => DB::table('audit_entries')->where('id', $entry->id)->update(['action' => 'edited'])); // a savepoint: PostgreSQL aborts the whole transaction on a refused statement
            $this->fail('an entry cannot be edited');
        } catch (QueryException) {
            $this->assertSame('asset.created', DB::table('audit_entries')->where('id', $entry->id)->value('action'));
        }

        try {
            DB::transaction(fn () => DB::table('audit_entries')->where('id', $entry->id)->delete());
            $this->fail('an entry cannot be deleted');
        } catch (QueryException) {
            $this->assertNotNull(DB::table('audit_entries')->where('id', $entry->id)->first());
        }
    }

    public function test_scenario_19_generate_quarterly_sla_report(): void
    {
        // The September quarter, with two real calls.
        $this->at('2026-09-14 09:00');
        $a = $this->logCall($this->requester, ['title' => 'Call A']);
        $this->at('2026-09-14 09:10');
        $this->inOrg(function () use ($a): void {
            $this->calls()->assign($a, $this->desk, $this->engineer);
            $this->calls()->start($a->refresh(), $this->engineer);
        });
        $this->at('2026-09-14 11:00');
        $this->inOrg(fn () => $this->calls()->resolve($a->refresh(), $this->engineer, 'Cleared the jam.'));
        $this->at('2026-09-14 11:30');
        $this->inOrg(fn () => app(SatisfactionRatings::class)->rate($a->refresh(), $this->requester, 5, 'Quick, thank you.'));
        $this->at('2026-12-07 10:00');
        $reviews = app(QuarterlyReviews::class);

        // Acceptance: the review is made from the calls of the quarter, is a numbered draft, cannot be signed without a summary or by its author, a different
        // executive signs it, and once signed it is final in the service and in the database.
        $review = $this->inOrg(fn () => $reviews->generate($this->executive, 2026, 3));
        $this->assertSame(1, $review->metrics['calls']['total']);
        $this->assertSame(ReviewStatus::Draft, $review->status);

        $this->inOrg(function () use ($reviews, $review): void {
            $reviews->writeNarrative($review->refresh(), $this->executive, ['summary' => 'The quarter went to plan.']);

            try {
                $reviews->signOff($review->refresh(), $this->executive);
                $this->fail('the author cannot sign');
            } catch (GovernanceRefused) {
                $this->assertSame(ReviewStatus::Draft, $review->refresh()->status);
            }

            $this->assertSame(ReviewStatus::SignedOff, $reviews->signOff($review->refresh(), $this->secondExecutive)->status);
        });

        try {
            DB::transaction(fn () => DB::table('sla_reviews')->where('id', $review->id)->update(['narrative' => '{"summary":"x"}']));
            $this->fail('a signed review is final in the database too');
        } catch (QueryException) {
            $this->assertSame(ReviewStatus::SignedOff, $review->refresh()->status);
        }
    }

    public function test_scenario_20_submit_timesheet(): void
    {
        $sheets = app(Timesheets::class);

        // Acceptance: a person keeps their own week; an empty sheet cannot be submitted; time is entered per day and activity; submitting locks the sheet;
        // a different person approves it (never its owner); a rejection needs a reason and sends it back for correction; an approved sheet is locked.
        $sheet = $this->inOrg(fn () => $sheets->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07')));

        try {
            $this->inOrg(fn () => $sheets->submit($sheet, $this->engineer));
            $this->fail('an empty sheet cannot be submitted');
        } catch (GovernanceRefused $e) {
            $this->assertStringContainsString('no time', $e->getMessage());
        }

        $this->inOrg(function () use ($sheets, $sheet): void {
            $sheets->addEntry($sheet, $this->engineer, '2026-12-07', 90, TimesheetActivity::Support, null, null, null);
            $sheets->addEntry($sheet->refresh(), $this->engineer, '2026-12-08', 45, TimesheetActivity::Maintenance, null, null, 'Fans');

            try {
                $sheets->addEntry($sheet->refresh(), $this->desk, '2026-12-09', 60, TimesheetActivity::Support, null, null, null);
                $this->fail('someone else cannot keep your sheet');
            } catch (GovernanceRefused) {
                $this->assertSame(2, $sheet->entries()->count());
            }

            $submitted = $sheets->submit($sheet->refresh(), $this->engineer);
            $this->assertSame(TimesheetStatus::Submitted, $submitted->status);
            $this->assertSame(135, $submitted->total_minutes);

            try {
                $sheets->decide($submitted->refresh(), $this->engineer, true, null);
                $this->fail('you cannot approve your own time');
            } catch (GovernanceRefused) {
                $this->assertSame(TimesheetStatus::Submitted, $submitted->refresh()->status);
            }

            try {
                $sheets->decide($submitted->refresh(), $this->executive, false, ' ');
                $this->fail('a rejection needs a reason');
            } catch (GovernanceRefused) {
                $this->assertSame(TimesheetStatus::Submitted, $submitted->refresh()->status);
            }

            $this->assertSame(TimesheetStatus::Rejected, $sheets->decide($submitted->refresh(), $this->executive, false, 'Missing Tuesday.')->status);
            $sheets->submit($sheet->refresh(), $this->engineer);
            $this->assertSame(TimesheetStatus::Approved, $sheets->decide($sheet->refresh(), $this->executive, true, null)->status);

            try {
                $sheets->addEntry($sheet->refresh(), $this->engineer, '2026-12-10', 30, TimesheetActivity::Other, null, null, null);
                $this->fail('an approved sheet is locked');
            } catch (GovernanceRefused) {
                $this->assertSame(2, $sheet->entries()->count());
            }
        });
    }
}
