<?php

namespace Tests\Feature\Support;

use App\Enums\IncidentStatus;
use App\Enums\ProblemStatus;
use App\Models\AuditEntry;
use App\Models\Incident;
use App\Models\Problem;
use App\Services\Support\Incidents;
use App\Services\Support\Problems;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class IncidentsAndProblemsTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    // ---- major incidents ---------------------------------------------------------------------------------------------

    public function test_a_major_incident_is_declared_with_calls_a_reference_and_an_audit_entry(): void
    {
        $a = $this->logCall();
        $b = $this->logCall($this->other);

        $incident = $this->inOrg(fn () => app(Incidents::class)->declare($this->desk, 'Network down', 1, 'No one can connect.', 'Head office', [$a->id, $b->id]));

        $this->assertSame('INC-000001', $incident->reference);
        $this->assertSame($incident->id, $a->fresh()->incident_id);
        $this->assertSame(2, $this->inOrg(fn () => $incident->calls()->count()));
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'incident.declared')->where('subject_id', $incident->id)->exists()));
    }

    public function test_only_incident_calls_can_be_linked_to_a_major_incident(): void
    {
        $request = $this->logCall(null, ['kind' => 'service_request']);

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => app(Incidents::class)->declare($this->desk, 'Outage', 2, null, null, [$request->id]));
    }

    public function test_the_incident_cannot_be_closed_without_its_review_or_while_calls_are_open(): void
    {
        $call = $this->logCall();
        $incidents = app(Incidents::class);
        $incident = $this->inOrg(fn () => $incidents->declare($this->desk, 'Network down', 1, null, null, [$call->id]));

        $this->inOrg(fn () => $incidents->transition($incident, $this->desk, IncidentStatus::Mitigated, 'Failed over to the backup link.'));
        $this->inOrg(fn () => $incidents->transition($incident, $this->desk, IncidentStatus::Resolved, 'Main link restored.'));

        try {
            $this->inOrg(fn () => $incidents->transition($incident, $this->desk, IncidentStatus::Closed));
            $this->fail('Closed with no review.');
        } catch (SupportRefused $e) {
            $this->assertStringContainsString('review', $e->getMessage());
        }

        $this->inOrg(fn () => $incidents->completeReview($incident, $this->desk, ['summary' => 'The link failed.', 'cause' => 'A cut cable.', 'improvements' => 'A second route.']));

        try {
            $this->inOrg(fn () => $incidents->transition($incident, $this->desk, IncidentStatus::Closed));
            $this->fail('Closed with an open call.');
        } catch (SupportRefused $e) {
            $this->assertStringContainsString('still open', $e->getMessage());
        }

        $this->inOrg(fn () => app(SupportCalls::class)->cancel($call, $this->requester, 'Covered by the incident.'));
        $closed = $this->inOrg(fn () => $incidents->transition($incident, $this->desk, IncidentStatus::Closed));

        $this->assertSame(IncidentStatus::Closed, $closed->status);
        $this->assertNotNull($closed->closed_at);
    }

    public function test_the_review_needs_its_fields_and_a_resolved_incident(): void
    {
        $incidents = app(Incidents::class);
        $incident = $this->inOrg(fn () => $incidents->declare($this->desk, 'Network down', 2, null, null));

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $incidents->completeReview($incident, $this->desk, ['summary' => 'x', 'cause' => 'y', 'improvements' => 'z']));
    }

    public function test_the_communication_log_keeps_who_said_what_to_whom(): void
    {
        $incidents = app(Incidents::class);
        $incident = $this->inOrg(fn () => $incidents->declare($this->desk, 'Network down', 2, null, null));
        $this->inOrg(fn () => $incidents->update($incident, $this->desk, 'stakeholders', 'We are working on it. Next update at 14:00.'));

        $update = $this->inOrg(fn () => $incident->updates()->firstOrFail());
        $this->assertSame('stakeholders', $update->audience);

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $incidents->update($incident, $this->desk, 'the press', 'x'));
    }

    public function test_incident_pages_are_for_support_and_management_is_for_the_support_roles(): void
    {
        $this->actingAs($this->requester)->get(route('incidents.index'))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('incidents.index'))->assertOk();
        $this->actingAs($this->auditor)->post(route('incidents.store'), ['title' => 'x', 'severity' => 2])->assertForbidden();

        $this->actingAs($this->desk)->post(route('incidents.store'), ['title' => 'Network down', 'severity' => 1, 'summary' => 'Everything is down.'])->assertRedirect();
        $incident = $this->inOrg(fn () => Incident::query()->firstOrFail());
        $this->actingAs($this->desk)->post(route('incidents.updates.store', $incident), ['audience' => 'internal', 'body' => 'Engineer is on the way.'])->assertRedirect();
        $this->actingAs($this->auditor)->get(route('incidents.show', $incident))->assertOk()->assertSee('Engineer is on the way.');
        $this->actingAs($this->desk)->post(route('incidents.status', $incident), ['status' => 'closed'])->assertSessionHasErrors('incident');
    }

    // ---- problems ----------------------------------------------------------------------------------------------------

    public function test_a_problem_links_several_incident_calls_and_only_incident_calls(): void
    {
        $a = $this->logCall();
        $b = $this->logCall($this->other);
        $request = $this->logCall(null, ['kind' => 'service_request']);
        $problems = app(Problems::class);

        $problem = $this->inOrg(fn () => $problems->create($this->consultant, 'Printers jam every week', 'Rollers wear out.', null, [$a->id, $b->id]));

        $this->assertSame('PRB-000001', $problem->reference);
        $this->assertSame(2, $this->inOrg(fn () => $problem->calls()->count()));

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $problems->link($problem, $request, $this->consultant));
    }

    public function test_the_problem_rules_for_known_error_resolved_and_closed(): void
    {
        $call = $this->logCall();
        $problems = app(Problems::class);
        $problem = $this->inOrg(fn () => $problems->create($this->consultant, 'Printers jam', 'Rollers wear out.', null, [$call->id]));

        foreach ([[ProblemStatus::KnownError, 'root cause'], [ProblemStatus::Resolved, 'permanent fix']] as [$next, $needs]) {
            try {
                $this->inOrg(fn () => $problems->transition($problem, $this->consultant, $next));
                $this->fail("Went to {$next->value} with nothing written.");
            } catch (SupportRefused $e) {
                $this->assertStringContainsString($needs, strtolower($e->getMessage()));
            }
        }

        $this->inOrg(fn () => $problems->write($problem, $this->consultant, ['root_cause' => 'Worn rollers', 'workaround' => 'Use printer B']));
        $known = $this->inOrg(fn () => $problems->transition($problem, $this->consultant, ProblemStatus::KnownError));
        $this->assertTrue($known->isKnownError());
        $this->assertNotNull($known->known_error_at);

        $this->inOrg(fn () => $problems->write($problem, $this->consultant, ['permanent_fix' => 'Replace the rollers', 'resolution' => 'Rollers replaced']));
        $this->inOrg(fn () => $problems->transition($problem, $this->consultant, ProblemStatus::Resolved));

        try {
            $this->inOrg(fn () => $problems->transition($problem, $this->consultant, ProblemStatus::Closed));
            $this->fail('Closed with no preventative action.');
        } catch (SupportRefused $e) {
            $this->assertStringContainsString('stop this happening again', $e->getMessage());
        }

        $this->inOrg(fn () => $problems->write($problem, $this->consultant, ['preventative_action' => 'Order spares quarterly']));

        try {
            $this->inOrg(fn () => $problems->transition($problem, $this->consultant, ProblemStatus::Closed));
            $this->fail('Closed with an open call.');
        } catch (SupportRefused $e) {
            $this->assertStringContainsString('still open', $e->getMessage());
        }

        $this->inOrg(fn () => app(SupportCalls::class)->cancel($call, $this->requester, 'Covered by the problem.'));
        $this->assertSame(ProblemStatus::Closed, $this->inOrg(fn () => $problems->transition($problem, $this->consultant, ProblemStatus::Closed))->status);

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $problems->write($problem, $this->consultant, ['impact' => 'More']));
    }

    public function test_a_known_errors_workaround_is_shown_on_its_calls(): void
    {
        $call = $this->logCall();
        $problems = app(Problems::class);
        $problem = $this->inOrg(fn () => $problems->create($this->consultant, 'Printers jam', 'Rollers wear out.', null, [$call->id]));
        $this->inOrg(fn () => $problems->write($problem, $this->consultant, ['root_cause' => 'Worn rollers', 'workaround' => 'Use printer B on the second floor']));
        $this->inOrg(fn () => $problems->transition($problem, $this->consultant, ProblemStatus::KnownError));

        $this->actingAs($this->requester)->get(route('support.show', $call))->assertOk()->assertSee('This is a known error')->assertSee('Use printer B on the second floor');
    }

    public function test_problem_pages_follow_the_permissions(): void
    {
        $this->actingAs($this->requester)->get(route('problems.index'))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('problems.index'))->assertOk();
        $this->actingAs($this->auditor)->post(route('problems.store'), ['title' => 'x', 'statement' => 'y'])->assertForbidden();

        $this->actingAs($this->consultant)->post(route('problems.store'), ['title' => 'Printers jam', 'statement' => 'Every week.'])->assertRedirect();
        $problem = $this->inOrg(fn () => Problem::query()->firstOrFail());
        $this->actingAs($this->consultant)->put(route('problems.update', $problem), ['root_cause' => 'Worn rollers'])->assertRedirect();
        $this->actingAs($this->auditor)->get(route('problems.show', $problem))->assertOk()->assertSee('Worn rollers');
        $this->actingAs($this->consultant)->post(route('problems.status', $problem), ['status' => 'closed'])->assertSessionHasErrors('problem');
    }
}
