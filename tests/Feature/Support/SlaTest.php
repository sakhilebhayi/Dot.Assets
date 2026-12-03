<?php

namespace Tests\Feature\Support;

use App\Models\SlaPolicy;
use App\Models\SlaTarget;
use App\Models\SupportCall;
use App\Services\Support\Sla;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportDefaults;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/**
 * The service levels with a frozen clock. Standard service, medium priority: respond within 180 working minutes, fix within 480 (one working day), a warning at 80%.
 * Support hours 08:30 to 16:30 Monday to Friday, Johannesburg, so 7 December 2026 is a Monday.
 */
class SlaTest extends TestCase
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

    private function sast(?CarbonInterface $t): ?string
    {
        return $t?->setTimezone('Africa/Johannesburg')->format('D Y-m-d H:i');
    }

    public function test_the_four_instants_are_counted_in_working_minutes_from_when_the_call_was_logged(): void
    {
        $this->at('2026-12-07 08:00');
        $call = $this->logCall();

        $this->assertSame('Mon 2026-12-07 11:30', $this->sast($call->response_due_at), '08:30 is the first working minute, plus 180');
        $this->assertSame('Mon 2026-12-07 10:54', $this->sast($call->response_warn_at), '80% of 180 is 144 minutes');
        $this->assertSame('Mon 2026-12-07 16:30', $this->sast($call->resolution_due_at), 'one working day');
        $this->assertSame('Mon 2026-12-07 14:54', $this->sast($call->resolution_warn_at), '80% of 480 is 384 minutes');
        $this->assertSame('Standard service', $this->inOrg(fn () => $call->policy->name));
    }

    public function test_a_call_logged_late_on_a_friday_is_due_on_monday(): void
    {
        $this->at('2026-12-11 16:00');
        $call = $this->logCall();

        $this->assertSame('Mon 2026-12-14 11:00', $this->sast($call->response_due_at), '30 minutes left on Friday, the other 150 from 08:30 on Monday');
    }

    public function test_priority_follows_impact_and_urgency(): void
    {
        $this->assertSame('critical', $this->logCall(null, ['impact' => 1, 'urgency' => 1])->priority->value);
        $this->assertSame('high', $this->logCall(null, ['impact' => 1, 'urgency' => 2])->priority->value);
        $this->assertSame('high', $this->logCall(null, ['impact' => 2, 'urgency' => 1])->priority->value);
        $this->assertSame('medium', $this->logCall(null, ['impact' => 2, 'urgency' => 2])->priority->value);
        $this->assertSame('low', $this->logCall(null, ['impact' => 3, 'urgency' => 3])->priority->value);
    }

    public function test_an_executive_requester_gets_the_executive_service(): void
    {
        $this->at('2026-12-07 08:30');
        $call = $this->logCall($this->executive, ['impact' => 1, 'urgency' => 1]);

        $this->assertSame('Executive service', $this->inOrg(fn () => $call->policy->name));
        $this->assertSame('Mon 2026-12-07 09:30', $this->sast($call->response_due_at), 'one hour for a critical call');
        $this->assertSame('Mon 2026-12-07 10:30', $this->sast($call->resolution_due_at), 'two hours');
    }

    public function test_the_clock_states_move_from_within_to_close_to_missed(): void
    {
        $this->at('2026-12-07 08:30');
        $call = $this->logCall();
        $sla = app(Sla::class);

        $this->at('2026-12-07 09:00');
        $this->assertSame(['response' => Sla::OK, 'resolution' => Sla::OK], $this->inOrg(fn () => $sla->quick($call->fresh())));

        $this->at('2026-12-07 11:00');
        $this->assertSame(['response' => Sla::WARNING, 'resolution' => Sla::OK], $this->inOrg(fn () => $sla->quick($call->fresh())));

        $this->at('2026-12-07 11:31');
        $this->assertSame(Sla::BREACHED, $this->inOrg(fn () => $sla->quick($call->fresh()))['response']);

        $this->at('2026-12-07 16:31');
        $state = $this->inOrg(fn () => $sla->state($call->fresh()));
        $this->assertSame(Sla::BREACHED, $state['resolution']['state']);
        $this->assertLessThan(0, $state['resolution']['minutes']);
    }

    public function test_minutes_left_are_working_minutes(): void
    {
        $this->at('2026-12-07 08:30');
        $call = $this->logCall();

        $this->at('2026-12-07 10:30');
        $state = $this->inOrg(fn () => app(Sla::class)->state($call->fresh()));

        $this->assertSame(60, $state['response']['minutes']);
        $this->assertSame(360, $state['resolution']['minutes']);
    }

    public function test_the_first_staff_action_answers_the_response_clock(): void
    {
        $this->at('2026-12-07 08:30');
        $call = $this->logCall();
        $this->at('2026-12-07 09:00');
        $this->inOrg(fn () => app(SupportCalls::class)->start($call, $this->desk));

        $this->at('2026-12-07 13:00');
        $state = $this->inOrg(fn () => app(Sla::class)->state($call->fresh()));

        $this->assertSame(Sla::MET, $state['response']['state'], 'answered at 09:00, long after the clock would have run out at 11:30');
    }

    public function test_waiting_stops_the_fix_clock_and_moves_it_by_the_working_time_lost(): void
    {
        $this->at('2026-12-07 08:30');
        $calls = app(SupportCalls::class);
        $call = $this->logCall();

        $this->at('2026-12-07 12:00');
        $this->inOrg(fn () => $calls->start($call, $this->desk));
        $this->inOrg(fn () => $calls->waitFor($call, $this->desk, 'requester', 'Please send the model number.'));
        $this->assertNotNull($call->fresh()->sla_paused_at);
        $this->assertSame(Sla::PAUSED, $this->inOrg(fn () => app(Sla::class)->state($call->fresh()))['resolution']['state']);

        $this->at('2026-12-08 09:00');
        $this->inOrg(fn () => $calls->resume($call, $this->desk));
        $fresh = $call->fresh();

        $this->assertNull($fresh->sla_paused_at);
        // 270 working minutes on Monday (12:00 to 16:30) and 30 on Tuesday (08:30 to 09:00): 300 minutes added to Monday 16:30.
        $this->assertSame('Tue 2026-12-08 13:30', $this->sast($fresh->resolution_due_at));
    }

    public function test_waiting_over_a_weekend_loses_only_the_working_minutes(): void
    {
        $this->at('2026-12-11 15:00');
        $calls = app(SupportCalls::class);
        $call = $this->logCall();
        $this->inOrg(fn () => $calls->start($call, $this->desk));
        $due = $call->fresh()->resolution_due_at;
        $this->inOrg(fn () => $calls->waitFor($call, $this->desk, 'vendor', 'Waiting for the supplier.'));

        $this->at('2026-12-14 09:00');
        $this->inOrg(fn () => $calls->resume($call, $this->desk));

        // Friday 15:00 to 16:30 is 90 minutes and Monday 08:30 to 09:00 is 30: 120 working minutes.
        $this->assertSame(120, app(SupportDefaults::class)->calendar()->minutesBetween(CarbonImmutable::parse('2026-12-11 15:00', 'Africa/Johannesburg'), CarbonImmutable::parse('2026-12-14 09:00', 'Africa/Johannesburg')));
        $this->assertGreaterThan($due->getTimestamp(), $call->fresh()->resolution_due_at->getTimestamp());
    }

    public function test_a_wait_outside_support_hours_moves_nothing(): void
    {
        $this->at('2026-12-07 15:00');
        $calls = app(SupportCalls::class);
        $call = $this->logCall();
        $this->inOrg(fn () => $calls->start($call, $this->desk));
        $due = $call->fresh()->resolution_due_at;

        $this->at('2026-12-07 17:00');
        $this->inOrg(fn () => $calls->waitFor($call, $this->desk, 'requester', 'Ring me back.'));
        $this->at('2026-12-08 08:00');
        $this->inOrg(fn () => $calls->resume($call, $this->desk));

        $this->assertSame($due->getTimestamp(), $call->fresh()->resolution_due_at->getTimestamp());
    }

    public function test_reopening_gives_a_fresh_fix_target_from_now(): void
    {
        $this->at('2026-12-07 08:30');
        $calls = app(SupportCalls::class);
        $call = $this->logCall();
        $this->inOrg(fn () => $calls->start($call, $this->desk));
        $this->inOrg(fn () => $calls->resolve($call, $this->desk, 'Cleared the jam.'));
        $this->assertSame(Sla::MET, $this->inOrg(fn () => app(Sla::class)->state($call->fresh()))['resolution']['state']);

        $this->at('2026-12-08 10:00');
        $this->inOrg(fn () => $calls->reopen($call, $this->requester, 'It jammed again.'));
        $fresh = $call->fresh();

        $this->assertNull($fresh->resolved_at);
        $this->assertSame(1, $fresh->reopen_count);
        $this->assertSame('Wed 2026-12-09 10:00', $this->sast($fresh->resolution_due_at), '480 working minutes from Tuesday 10:00: 390 that day and 90 on Wednesday');
    }

    public function test_the_settings_change_what_a_new_call_gets(): void
    {
        $this->at('2026-12-07 08:30');
        $this->inOrg(function () {
            app(SupportDefaults::class)->ensure();
            $policy = SlaPolicy::query()->where('is_default', true)->firstOrFail();
            SlaTarget::query()->where('sla_policy_id', $policy->id)->where('priority', 'medium')->update(['response_minutes' => 30, 'resolution_minutes' => 60]);
        });

        $call = $this->logCall();

        $this->assertSame('Mon 2026-12-07 09:00', $this->sast($call->response_due_at));
        $this->assertSame('Mon 2026-12-07 09:30', $this->sast($call->resolution_due_at));
    }

    public function test_a_continuous_policy_counts_nights_and_weekends(): void
    {
        $this->at('2026-12-12 10:00');
        $this->inOrg(function () {
            app(SupportDefaults::class)->ensure();
            SlaPolicy::query()->where('is_default', true)->update(['continuous' => true]);
        });

        $call = $this->logCall();

        $this->assertSame('Sat 2026-12-12 13:00', $this->sast($call->response_due_at), 'a Saturday morning counts: 180 minutes on the wall clock');
    }

    public function test_every_stored_instant_is_a_call_column_the_evaluator_can_query(): void
    {
        $call = $this->logCall();

        $this->assertInstanceOf(SupportCall::class, SupportCall::query()->forOrganisation($this->team->id)->where('resolution_due_at', '>', now()->subDay())->first());
        $this->assertNotNull($call->response_warn_at);
    }
}
