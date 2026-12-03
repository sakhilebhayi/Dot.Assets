<?php

namespace Tests\Feature\Support;

use App\Enums\Role;
use App\Enums\SupportStatus;
use App\Models\AuditEntry;
use App\Models\RegisterDocument;
use App\Models\RoleAssignment;
use App\Models\SupportCall;
use App\Models\SupportCallEvent;
use App\Notifications\SupportNotice;
use App\Services\Audit\AuditLog;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportNumbers;
use App\Services\Support\SupportRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class SupportCallsTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    private SupportCalls $calls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        $this->calls = app(SupportCalls::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    /** @return array<string, list<string>> */
    private function table(): array
    {
        $out = [];

        foreach (SupportStatus::cases() as $status) {
            $out[$status->value] = array_map(fn (SupportStatus $s) => $s->value, $status->transitions());
        }

        return $out;
    }

    public function test_the_status_table_matches_the_golden_file(): void
    {
        $path = __DIR__.'/golden/transitions.json';
        $json = json_encode($this->table(), JSON_PRETTY_PRINT)."\n";

        if (getenv('GOLDEN') === '1') {
            file_put_contents($path, $json);
        }

        $this->assertSame(file_get_contents($path), $json, 'The support workflow changed. If that is intended, regenerate with GOLDEN=1 and review the diff.');
    }

    public function test_a_cancelled_call_goes_nowhere_and_a_closed_one_only_reopens(): void
    {
        $this->assertSame([], SupportStatus::Cancelled->transitions());
        $this->assertSame(['in_progress', 'new'], $this->table()['closed']);
    }

    public function test_logging_a_call_gives_it_a_reference_a_history_line_and_an_audit_entry(): void
    {
        $call = $this->logCall();

        $this->assertSame('CALL-000001', $call->reference);
        $this->assertSame(SupportStatus::New, $call->status);
        $this->assertSame(1, $call->line);
        $this->inOrg(function () use ($call) {
            $this->assertSame(['created'], SupportCallEvent::query()->where('support_call_id', $call->id)->get()->map(fn ($e) => $e->kind->value)->all());
            $this->assertTrue(AuditEntry::query()->where('action', 'support.call.created')->where('subject_id', $call->id)->exists());
        });
        $this->assertSame('CALL-000002', $this->logCall()->reference);
    }

    public function test_a_call_needs_a_title_a_description_and_valid_answers(): void
    {
        foreach ([['title' => ' '], ['description' => ''], ['impact' => 4], ['urgency' => 0], ['kind' => 'wish'], ['category' => 'magic']] as $bad) {
            try {
                $this->logCall(null, $bad);
                $this->fail('Accepted '.json_encode($bad));
            } catch (SupportRefused) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(0, $this->inOrg(fn () => SupportCall::query()->count()));
    }

    public function test_only_assets_the_requester_can_see_may_be_named(): void
    {
        $asset = $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager));

        $this->expectException(SupportRefused::class);
        // A read-only person holds assets.view, so a real asset is fine; a number that is not in the register is not.
        $this->logCall($this->requester, ['asset_ids' => [$asset->id]]);
        $this->logCall($this->requester, ['asset_ids' => [999999]]);
    }

    public function test_the_workflow_from_desk_to_confirmation(): void
    {
        $call = $this->logCall();

        $started = $this->inOrg(fn () => $this->calls->start($call, $this->desk));
        $this->assertSame(SupportStatus::InProgress, $started->status);
        $this->assertSame($this->desk->id, $started->assigned_to);
        $this->assertNotNull($started->responded_at);

        $resolved = $this->inOrg(fn () => $this->calls->resolve($call, $this->desk, 'Cleared the jam.', 'Worn roller'));
        $this->assertSame(SupportStatus::Resolved, $resolved->status);
        $this->assertSame('Worn roller', $resolved->root_cause);

        $closed = $this->inOrg(fn () => $this->calls->confirm($call, $this->requester));
        $this->assertSame(SupportStatus::Closed, $closed->status);
        $this->assertNotNull($closed->closed_at);
        $this->assertSame('CALL-000001', $closed->reference);
    }

    public function test_escalation_keeps_the_reference_and_the_clock_and_queues_it_for_the_next_line(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));
        $due = $call->fresh()->resolution_due_at;

        $escalated = $this->inOrg(fn () => $this->calls->escalate($call, $this->desk, 'Needs a technician.'));
        $this->assertSame($call->reference, $escalated->reference);
        $this->assertSame(2, $escalated->line);
        $this->assertNull($escalated->assigned_to);
        $this->assertSame(SupportStatus::Escalated, $escalated->status);
        $this->assertSame(1, $escalated->escalation_count);
        $this->assertSame($due->getTimestamp(), $escalated->resolution_due_at->getTimestamp());

        $again = $this->inOrg(fn () => $this->calls->escalate($call, $this->consultant, 'Needs the vendor engineer.'));
        $this->assertSame(3, $again->line);
        $this->assertSame($call->reference, $again->reference);

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $this->calls->escalate($call, $this->engineer, 'Nowhere left.'));
    }

    public function test_every_hand_off_is_recorded_in_the_history(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->escalate($call, $this->desk, 'First hand-off.'));
        $this->inOrg(fn () => $this->calls->escalate($call, $this->consultant, 'Second hand-off.'));

        $lines = $this->inOrg(fn () => SupportCallEvent::query()->where('support_call_id', $call->id)->where('kind', 'escalated')->orderBy('id')->get());

        $this->assertCount(2, $lines);
        $this->assertSame([1, 2], [$lines[0]->data['from_line'], $lines[1]->data['from_line']]);
        $this->assertSame('Second hand-off.', $lines[1]->body);
    }

    public function test_a_desk_agent_cannot_take_a_line_two_call_but_an_engineer_can_take_any(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->escalate($call, $this->desk, 'Up.'));

        try {
            $this->inOrg(fn () => $this->calls->start($call, $this->desk));
            $this->fail('A line-1 agent took a line-2 call.');
        } catch (SupportRefused $e) {
            $this->assertStringContainsString('your role does not cover it', $e->getMessage());
        }

        $this->assertSame($this->engineer->id, $this->inOrg(fn () => $this->calls->start($call, $this->engineer))->assigned_to);
    }

    public function test_assignment_goes_only_to_someone_who_can_work_the_line(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->escalate($call, $this->desk, 'Up.'));

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $this->calls->assign($call, $this->admin, $this->desk));
    }

    public function test_assigning_moves_a_new_call_to_assigned_and_tells_the_assignee(): void
    {
        Notification::fake();
        $call = $this->logCall();

        $assigned = $this->inOrg(fn () => $this->calls->assign($call, $this->admin, $this->consultant));

        $this->assertSame(SupportStatus::Assigned, $assigned->status);
        Notification::assertSentTo($this->consultant, SupportNotice::class, fn ($n) => $n->type === 'support.assigned');
    }

    public function test_the_desk_is_told_about_a_new_call_but_the_requester_is_not_told_about_their_own(): void
    {
        Notification::fake();
        $this->logCall($this->desk);
        Notification::assertNothingSent();

        $this->logCall($this->requester);
        Notification::assertSentTo($this->desk, SupportNotice::class, fn ($n) => $n->type === 'support.new');
        Notification::assertNotSentTo($this->requester, SupportNotice::class);
    }

    public function test_waiting_needs_a_reason_and_the_requester_replying_puts_it_back_in_progress(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));

        try {
            $this->inOrg(fn () => $this->calls->waitFor($call, $this->desk, 'requester', '  '));
            $this->fail('Waited with no reason.');
        } catch (SupportRefused) {
            $this->assertTrue(true);
        }

        $this->inOrg(fn () => $this->calls->waitFor($call, $this->desk, 'requester', 'What model is it?'));
        $this->assertSame(SupportStatus::PendingRequester, $call->fresh()->status);

        $this->inOrg(fn () => $this->calls->comment($call, $this->requester, 'It is a HP 400.'));
        $fresh = $call->fresh();

        $this->assertSame(SupportStatus::InProgress, $fresh->status);
        $this->assertNull($fresh->sla_paused_at);
    }

    public function test_an_internal_note_is_stored_internal_and_does_not_count_as_a_reply(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->comment($call, $this->desk, 'Looks like the roller again.', true));

        $this->assertNull($call->fresh()->responded_at);
        $this->assertSame('internal', $this->inOrg(fn () => SupportCallEvent::query()->where('kind', 'note')->firstOrFail())->visibility);

        $this->inOrg(fn () => $this->calls->comment($call, $this->desk, 'We are on it.'));
        $this->assertNotNull($call->fresh()->responded_at);
    }

    public function test_a_resolved_call_can_be_reopened_and_comes_back_in_progress_with_its_owner(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));
        $this->inOrg(fn () => $this->calls->resolve($call, $this->desk, 'Done.'));

        $reopened = $this->inOrg(fn () => $this->calls->reopen($call, $this->requester, 'Still jammed.'));

        $this->assertSame(SupportStatus::InProgress, $reopened->status);
        $this->assertSame($this->desk->id, $reopened->assigned_to);
        $this->assertSame(1, $reopened->reopen_count);
        $this->assertSame($call->reference, $reopened->reference);
    }

    public function test_a_call_closed_long_ago_is_not_reopened(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));
        $this->inOrg(fn () => $this->calls->resolve($call, $this->desk, 'Done.'));
        $this->inOrg(fn () => $this->calls->confirm($call, $this->requester));

        $this->at('2026-12-20 10:00');

        $this->expectExceptionMessage('closed more than 7 days ago');
        $this->inOrg(fn () => $this->calls->reopen($call, $this->requester, 'Back again.'));
    }

    public function test_cancelling_needs_a_reason_and_a_cancelled_call_is_final(): void
    {
        $call = $this->logCall();
        $cancelled = $this->inOrg(fn () => $this->calls->cancel($call, $this->requester, 'Fixed it myself.'));

        $this->assertSame(SupportStatus::Cancelled, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);

        $this->expectException(SupportRefused::class);
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));
    }

    public function test_a_resolved_call_cannot_be_escalated_or_worked(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));
        $this->inOrg(fn () => $this->calls->resolve($call, $this->desk, 'Done.'));

        foreach ([fn () => $this->calls->escalate($call, $this->desk, 'x'), fn () => $this->calls->start($call, $this->desk), fn () => $this->calls->waitFor($call, $this->desk, 'vendor', 'x')] as $try) {
            try {
                $this->inOrg($try);
                $this->fail('A resolved call was worked.');
            } catch (SupportRefused) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_changing_the_priority_recounts_the_targets_from_when_the_call_was_logged(): void
    {
        $call = $this->logCall(null, ['impact' => 3, 'urgency' => 3]);
        $low = $call->resolution_due_at;

        $changed = $this->inOrg(fn () => $this->calls->reprioritise($call, $this->desk, 1, 1, 'The whole floor is affected.'));

        $this->assertSame('critical', $changed->priority->value);
        $this->assertLessThan($low->getTimestamp(), $changed->resolution_due_at->getTimestamp());
        $this->assertNull($changed->resolution_warned_at);
    }

    public function test_every_state_change_is_in_the_audit_chain(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => $this->calls->start($call, $this->desk));
        $this->inOrg(fn () => $this->calls->escalate($call, $this->desk, 'Up.'));
        $this->inOrg(fn () => $this->calls->start($call, $this->consultant));
        $this->inOrg(fn () => $this->calls->resolve($call, $this->consultant, 'Done.'));
        $this->inOrg(fn () => $this->calls->confirm($call, $this->requester));

        $actions = $this->inOrg(fn () => AuditEntry::query()->where('subject_type', 'support_call')->where('subject_id', $call->id)->orderBy('id')->pluck('action')->all());

        $this->assertSame(['support.call.created', 'support.call.started', 'support.call.escalated', 'support.call.started', 'support.call.resolved', 'support.call.confirmed'], $actions);
        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
    }

    public function test_numbers_are_per_organisation_and_a_rolled_back_call_gives_its_number_back(): void
    {
        [$otherTeam, $otherOwner] = $this->company('Other Ltd');
        $this->inOrg(fn () => RoleAssignment::query()->create(['user_id' => $otherOwner->id, 'role' => Role::SystemAdministrator]), $otherTeam);

        $this->assertSame('CALL-000001', $this->logCall()->reference);
        $theirs = $this->inOrg(fn () => $this->calls->create($otherOwner, ['kind' => 'incident', 'category' => 'other', 'title' => 'Theirs', 'description' => 'Theirs.', 'impact' => 3, 'urgency' => 3]), $otherTeam);
        $this->assertSame('CALL-000001', $theirs->reference, 'a separate sequence');

        try {
            $this->inOrg(fn () => DB::transaction(function () {
                app(SupportNumbers::class)->next(SupportNumbers::CALL);
                throw new \RuntimeException('roll back');
            }));
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame('CALL-000002', $this->logCall()->reference, 'no gap after a rollback');
    }

    public function test_an_attachment_is_stored_and_listed_in_the_history(): void
    {
        $call = $this->logCall();
        $pdf = tempnam(sys_get_temp_dir(), 'sp').'.pdf';
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        $this->inOrg(fn () => $this->calls->attach($call, $this->requester, new UploadedFile($pdf, 'photo.pdf', 'application/pdf', null, true)));
        @unlink($pdf);

        $this->assertSame(1, $this->inOrg(fn () => RegisterDocument::query()->where('subject_type', 'support_call')->where('subject_id', $call->id)->count()));
        $this->assertSame('photo.pdf', $this->inOrg(fn () => SupportCallEvent::query()->where('kind', 'attachment')->firstOrFail())->body);
    }
}
