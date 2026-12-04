<?php

namespace Tests\Feature\Governance;

use App\Enums\ChangeOutcome;
use App\Enums\ChangeStatus;
use App\Enums\ChangeType;
use App\Enums\Role;
use App\Models\AuditEntry;
use App\Services\Governance\ChangeRequests;
use App\Services\Governance\GovernanceRefused;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** Spec section 24: requests, approvals by different people, windows that may not clash, and the order things happen in. */
class ChangeManagementTest extends TestCase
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

    private function service(): ChangeRequests
    {
        return app(ChangeRequests::class);
    }

    public function test_the_state_machine_matches_the_golden_table(): void
    {
        $table = [];

        foreach (ChangeStatus::cases() as $status) {
            $table[$status->value] = array_map(fn (ChangeStatus $s) => $s->value, $status->transitions());
        }

        $path = __DIR__.'/golden/change-transitions.json';
        $json = json_encode($table, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

        if (getenv('GOLDEN') === '1') {
            file_put_contents($path, $json);
        }

        $this->assertSame($json, file_get_contents($path), 'change-transitions.json is out of date. If the change is intended, regenerate it with GOLDEN=1 and review the diff.');
    }

    public function test_a_normal_change_needs_two_different_approvers_and_never_the_requester(): void
    {
        $change = $this->change($this->executive);

        $this->inOrg(function () use ($change) {
            $this->service()->submit($change, $this->executive);

            try {
                $this->service()->decide($change->refresh(), $this->executive, true, null);
                $this->fail('the person who asked cannot decide');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('own', strtolower($e->getMessage()));
            }

            $afterOne = $this->service()->decide($change->refresh(), $this->secondExecutive, true, null);
            $this->assertSame(ChangeStatus::Submitted, $afterOne->status, 'one approval of two is not enough');

            try {
                $this->service()->decide($change->refresh(), $this->secondExecutive, true, null);
                $this->fail('the same person cannot decide twice');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('already', $e->getMessage());
            }

            $done = $this->service()->decide($change->refresh(), $this->financeManager, true, null);
            $this->assertSame(ChangeStatus::Approved, $done->status);
        });
    }

    public function test_someone_outside_the_approver_roles_cannot_decide(): void
    {
        $change = $this->change($this->engineer);

        $this->inOrg(function () use ($change) {
            $this->service()->submit($change, $this->engineer);
            $this->expectException(GovernanceRefused::class);
            $this->service()->decide($change->refresh(), $this->desk, true, null);
        });
    }

    public function test_a_rejection_needs_a_reason_and_ends_the_round(): void
    {
        $change = $this->change($this->engineer);

        $this->inOrg(function () use ($change) {
            $this->service()->submit($change, $this->engineer);

            try {
                $this->service()->decide($change->refresh(), $this->executive, false, ' ');
                $this->fail('a rejection says why');
            } catch (GovernanceRefused) {
                $this->assertSame(ChangeStatus::Submitted, $change->refresh()->status);
            }

            $this->assertSame(ChangeStatus::Rejected, $this->service()->decide($change->refresh(), $this->executive, false, 'No back-out plan we can trust.')->status);
        });
    }

    public function test_a_standard_change_is_approved_the_moment_it_is_submitted(): void
    {
        $change = $this->change($this->engineer, null, [], ChangeType::Standard);

        $this->inOrg(fn () => $this->assertSame(ChangeStatus::Approved, $this->service()->submit($change, $this->engineer)->status));
    }

    public function test_an_incomplete_change_cannot_be_submitted(): void
    {
        $change = $this->change($this->engineer, null, ['backout_plan' => '']);

        $this->inOrg(function () use ($change) {
            $this->expectException(GovernanceRefused::class);
            $this->expectExceptionMessage('undo');
            $this->service()->submit($change, $this->engineer);
        });
    }

    public function test_overlapping_windows_on_the_same_asset_are_refused_but_touching_windows_are_not(): void
    {
        $asset = $this->asset();
        $first = $this->approvedChange($asset);
        $this->inOrg(fn () => $this->service()->schedule($first, $this->engineer));

        // Starts exactly when the first ends: no clash.
        $touching = $this->approvedChange($asset, ['window_start' => $first->window_end, 'window_end' => $first->window_end->addHour()]);
        $this->inOrg(fn () => $this->assertSame(ChangeStatus::Scheduled, $this->service()->schedule($touching, $this->engineer)->status));

        // Starts in the middle of the first: clash.
        $clash = $this->approvedChange($asset, ['window_start' => $first->window_start->addHour(), 'window_end' => $first->window_end->addMinutes(30)]);

        $this->inOrg(function () use ($clash) {
            try {
                $this->service()->schedule($clash, $this->engineer);
                $this->fail('overlap on the same asset');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('overlaps', $e->getMessage());
            }
        });

        // Another asset is free at the same time.
        $elsewhere = $this->approvedChange($this->asset('Other switch'), ['window_start' => $first->window_start, 'window_end' => $first->window_end]);
        $this->inOrg(fn () => $this->assertSame(ChangeStatus::Scheduled, $this->service()->schedule($elsewhere, $this->engineer)->status));
    }

    public function test_an_emergency_change_may_overlap_and_the_clash_is_recorded(): void
    {
        $asset = $this->asset();
        $first = $this->approvedChange($asset);
        $this->inOrg(fn () => $this->service()->schedule($first, $this->engineer));

        $emergency = $this->change($this->engineer, $asset, ['window_start' => $first->window_start, 'window_end' => $first->window_end], ChangeType::Emergency);

        $this->inOrg(function () use ($emergency) {
            $this->service()->submit($emergency, $this->engineer);
            $this->service()->decide($emergency->refresh(), $this->executive, true, null);
            $this->assertSame(ChangeStatus::Scheduled, $this->service()->schedule($emergency->refresh(), $this->engineer)->status);
        });

        $entry = $this->inOrg(fn () => AuditEntry::query()->where('action', 'change.scheduled')->where('subject_id', $emergency->id)->firstOrFail());
        $this->assertSame(['RFC-000001'], json_decode((string) $entry->getRawOriginal('after'), true)['overridden_conflicts'] ?? []);
    }

    public function test_a_change_goes_through_to_review_and_closing_in_order(): void
    {
        $change = $this->approvedChange();

        $this->inOrg(function () use ($change) {
            $s = $this->service();
            $s->schedule($change->refresh(), $this->engineer);
            $s->start($change->refresh(), $this->engineer);
            $s->implemented($change->refresh(), $this->engineer);
            $s->review($change->refresh(), $this->engineer, ChangeOutcome::Successful, 'It went to plan.');
            $this->assertSame(ChangeStatus::Closed, $s->close($change->refresh(), $this->engineer)->status);
        });

        $this->inOrg(function () use ($change) {
            $this->expectException(GovernanceRefused::class);
            $this->service()->start($change->refresh(), $this->engineer);
        });
    }

    public function test_another_company_cannot_open_the_change(): void
    {
        $change = $this->change();
        [$otherTeam, $otherOwner] = $this->company('Globex');
        $otherAdmin = $this->member($otherTeam, Role::SystemAdministrator);

        $this->actingAs($otherAdmin)->get(route('changes.show', $change))->assertNotFound();
        $this->assertSame(ChangeStatus::Draft, $change->refresh()->status);
    }

    public function test_a_window_must_end_after_it_starts(): void
    {
        $start = CarbonImmutable::parse('2026-12-12 20:00', 'Africa/Johannesburg');
        $this->expectException(GovernanceRefused::class);
        $this->change($this->engineer, null, ['window_start' => $start, 'window_end' => $start->subHour()]);
    }
}
