<?php

namespace Tests\Feature\Governance;

use App\Enums\ChangeStatus;
use App\Enums\ReleaseStatus;
use App\Models\ChangeApproval;
use App\Services\Audit\AuditLog;
use App\Services\Governance\ChangeRequests;
use App\Services\Governance\Releases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** The governance screens, through the real routes: who may open and do what, honest empty states, evidence uploads and an unbroken audit chain. */
class GovernanceHttpTest extends TestCase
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

    public function test_a_reader_sees_changes_but_cannot_ask_or_decide(): void
    {
        $change = $this->change($this->engineer);
        $this->inOrg(fn () => app(ChangeRequests::class)->submit($change, $this->engineer));

        $this->actingAs($this->requester)->get(route('changes.index'))->assertOk();
        $this->actingAs($this->requester)->get(route('changes.show', $change))->assertOk();
        $this->actingAs($this->requester)->get(route('changes.create'))->assertForbidden();
        $this->actingAs($this->requester)->post(route('changes.decide', $change), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->auditor)->post(route('changes.decide', $change), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->requester)->get(route('contracts.index'))->assertForbidden();
        $this->actingAs($this->requester)->get(route('timesheets.index'))->assertForbidden();
        $this->actingAs($this->requester)->get(route('governance.index'))->assertForbidden();
    }

    public function test_an_approver_decides_through_the_screen_and_the_requester_cannot_decide_their_own(): void
    {
        $change = $this->change($this->executive);
        $this->inOrg(fn () => app(ChangeRequests::class)->submit($change, $this->executive));

        $this->actingAs($this->executive)->post(route('changes.decide', $change), ['decision' => 'approve'])->assertSessionHasErrors();
        $this->assertSame(0, ChangeApproval::withoutGlobalScopes()->count(), 'the requester decided nothing');

        $this->actingAs($this->secondExecutive)->post(route('changes.decide', $change), ['decision' => 'approve'])->assertRedirect();
        $this->assertSame(ChangeStatus::Submitted, $change->refresh()->status, 'one of two approvals');

        $this->actingAs($this->financeManager)->post(route('changes.decide', $change), ['decision' => 'reject'])->assertSessionHasErrors();
        $this->assertSame(ChangeStatus::Submitted, $change->refresh()->status, 'a rejection without a reason is refused');
    }

    public function test_the_dashboard_says_so_when_there_is_nothing_to_report(): void
    {
        $this->actingAs($this->executive)->get(route('governance.index'))->assertOk()->assertSee('No data yet');
    }

    public function test_test_evidence_is_checked_by_its_content_not_its_name(): void
    {
        $release = $this->inOrg(function () {
            $release = app(Releases::class)->create($this->consultant, 'Evidence release', null, null, null);
            app(Releases::class)->attach($release, $this->approvedChange(), $this->consultant);
            app(Releases::class)->addCase($release, $this->consultant, 'Opens', 'Open it.', 'It opens.', true, null);
            app(Releases::class)->transition($release->refresh(), $this->consultant, ReleaseStatus::InUat);

            return $release->refresh();
        });
        $case = $release->cases()->withoutGlobalScopes()->firstOrFail();

        $bad = UploadedFile::fake()->createWithContent('evidence.pdf', "MZ\x90\x00\x03 this is a program, not a pdf");
        $this->actingAs($this->engineer)->post(route('releases.cases.run', $case), ['result' => 'pass', 'evidence' => $bad])->assertSessionHasErrors();

        $good = UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->actingAs($this->engineer)->post(route('releases.cases.run', $case), ['result' => 'pass', 'notes' => 'Worked.', 'evidence' => $good])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_after_all_of_it_the_audit_chain_still_verifies(): void
    {
        $change = $this->approvedChange();
        $this->inOrg(fn () => app(ChangeRequests::class)->schedule($change, $this->engineer));

        $result = $this->inOrg(fn () => app(AuditLog::class)->verify($this->team->id));

        $this->assertTrue($result['ok'] ?? $result['valid'] ?? false, json_encode($result));
    }
}
