<?php

namespace Tests\Feature\Support;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\SupportCall;
use App\Models\SupportCallEvent;
use App\Notifications\SupportNotice;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportEvaluator;
use App\Services\Support\SupportMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/** Standard service, medium call logged Monday 08:30: warns at 10:54 (response) and 14:54 (fix), misses at 11:30 and 16:30. */
class SupportEvaluatorTest extends TestCase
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

    /** @return array{warnings: int, breaches: int, closed: int} */
    private function evaluate(): array
    {
        return $this->inOrg(fn () => app(SupportEvaluator::class)->run());
    }

    public function test_it_warns_once_before_a_target_and_records_the_breach_once_after_it(): void
    {
        Notification::fake();
        $this->at('2026-12-07 08:30');
        $call = $this->logCall();

        $this->at('2026-12-07 10:00');
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $this->evaluate());

        $this->at('2026-12-07 11:00');
        $this->assertSame(['warnings' => 1, 'breaches' => 0, 'closed' => 0], $this->evaluate(), 'the response warning');
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $this->evaluate(), 'not raised twice');

        $this->at('2026-12-07 11:31');
        $this->assertSame(['warnings' => 0, 'breaches' => 1, 'closed' => 0], $this->evaluate(), 'the response target is missed');
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $this->evaluate());

        $this->at('2026-12-07 15:00');
        $this->assertSame(['warnings' => 1, 'breaches' => 0, 'closed' => 0], $this->evaluate(), 'the fix warning');

        $this->at('2026-12-07 16:31');
        $this->assertSame(['warnings' => 0, 'breaches' => 1, 'closed' => 0], $this->evaluate(), 'the fix target is missed');

        $kinds = $this->inOrg(fn () => SupportCallEvent::query()->where('support_call_id', $call->id)->whereIn('kind', ['sla_warning', 'sla_breach'])->orderBy('id')->pluck('kind')->map(fn ($k) => $k->value)->all());
        $this->assertSame(['sla_warning', 'sla_breach', 'sla_warning', 'sla_breach'], $kinds);
        Notification::assertSentTo($this->desk, SupportNotice::class, fn ($n) => $n->type === 'support.sla_breach');
    }

    public function test_an_answered_call_is_not_warned_about_its_response(): void
    {
        $this->at('2026-12-07 08:30');
        $call = $this->logCall();
        $this->at('2026-12-07 09:00');
        $this->inOrg(fn () => app(SupportCalls::class)->start($call, $this->desk));

        $this->at('2026-12-07 11:45');
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $this->evaluate());
    }

    public function test_a_waiting_call_is_not_warned_about_its_fix_target(): void
    {
        $this->at('2026-12-07 08:30');
        $calls = app(SupportCalls::class);
        $call = $this->logCall();
        $this->at('2026-12-07 09:00');
        $this->inOrg(fn () => $calls->start($call, $this->desk));
        $this->inOrg(fn () => $calls->waitFor($call, $this->desk, 'requester', 'Which printer?'));

        $this->at('2026-12-07 16:45');
        $this->assertSame(['warnings' => 0, 'breaches' => 0, 'closed' => 0], $this->evaluate());
    }

    public function test_a_call_long_overdue_gets_the_breach_and_not_a_warning_as_well(): void
    {
        $this->at('2026-12-07 08:30');
        $this->logCall();

        $this->at('2026-12-09 09:00');
        $counts = $this->evaluate();

        $this->assertSame(0, $counts['warnings']);
        $this->assertSame(2, $counts['breaches'], 'the response target and the fix target');
    }

    public function test_it_closes_a_resolved_call_nobody_answered_after_five_days(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => app(SupportCalls::class)->start($call, $this->desk));
        $this->inOrg(fn () => app(SupportCalls::class)->resolve($call, $this->desk, 'Done.'));

        $this->at('2026-12-11 10:00');
        $this->assertSame(0, $this->evaluate()['closed']);

        $this->at('2026-12-12 10:01');
        $this->assertSame(1, $this->evaluate()['closed']);
        $this->assertSame('closed', $call->fresh()->status->value);
        $this->assertSame(0, $this->evaluate()['closed']);
    }

    public function test_the_command_runs_every_organisation_and_only_theirs(): void
    {
        Notification::fake();
        $this->at('2026-12-07 08:30');
        $mine = $this->logCall();
        [$otherTeam, $otherOwner] = $this->company('Rival Ltd');
        $this->inOrg(fn () => RoleAssignment::query()->create(['user_id' => $otherOwner->id, 'role' => Role::SystemAdministrator]), $otherTeam);
        $theirs = $this->inOrg(fn () => app(SupportCalls::class)->create($otherOwner, ['kind' => 'incident', 'category' => 'other', 'title' => 'Theirs', 'description' => 'x', 'impact' => 2, 'urgency' => 2]), $otherTeam);

        $this->at('2026-12-07 17:00');
        $this->artisan('assets:support-evaluate')->expectsOutputToContain('0 warning(s), 4 breach(es)')->assertSuccessful();

        $this->assertNotNull(SupportCall::query()->forOrganisation($this->team->id)->find($mine->id)->resolution_breached_at);
        $this->assertNotNull(SupportCall::query()->forOrganisation($otherTeam->id)->find($theirs->id)->resolution_breached_at);
    }

    public function test_the_monitor_counts_what_is_open_and_how_the_targets_stand(): void
    {
        $this->at('2026-12-07 08:30');
        $this->logCall();
        $this->logCall();
        $done = $this->logCall();
        $this->inOrg(fn () => app(SupportCalls::class)->start($done, $this->desk));
        $this->inOrg(fn () => app(SupportCalls::class)->resolve($done, $this->desk, 'Done.'));

        $this->at('2026-12-07 11:00');
        $s = $this->inOrg(fn () => app(SupportMonitor::class)->summary(30));

        $this->assertSame(2, $s['open']);
        $this->assertSame(2, $s['unassigned']);
        $this->assertSame(['ok' => 0, 'warning' => 2, 'breached' => 0], $s['response']);
        $this->assertSame(['ok' => 2, 'warning' => 0, 'breached' => 0], $s['resolution']);
        $this->assertSame(1, $s['compliance']['total']);
        $this->assertSame(100, $s['compliance']['resolution_percent']);

        $this->at('2026-12-07 17:00');
        $late = $this->inOrg(fn () => app(SupportMonitor::class)->summary(30));
        $this->assertSame(2, $late['resolution']['breached']);
        $this->assertCount(2, $late['worst']);
    }
}
