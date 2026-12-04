<?php

namespace Tests\Feature\Governance;

use App\Enums\ContractStatus;
use App\Enums\Role;
use App\Enums\TimesheetActivity;
use App\Enums\TimesheetStatus;
use App\Models\SlaContract;
use App\Services\Governance\Contracts;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\Timesheets;
use App\Services\Governance\Utilisation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** Spec sections 37 and 38: contracts that owe credits when a promise is missed, and weekly time that locks once it is approved. */
class TimesheetsAndContractsTest extends TestCase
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

    private function sheets(): Timesheets
    {
        return app(Timesheets::class);
    }

    private function contract(array $overrides = []): SlaContract
    {
        return $this->inOrg(fn () => app(Contracts::class)->create($this->admin, array_merge([
            'vendor' => 'Fixit Ltd', 'title' => 'Hardware support', 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'renewal_notice_days' => 60, 'monthly_fee' => '10 000,50',
        ], $overrides)));
    }

    // ---- timesheets --------------------------------------------------------------------------------------------------

    public function test_a_week_is_one_sheet_per_person_whatever_day_it_is_opened_on(): void
    {
        $this->inOrg(function () {
            $wednesday = CarbonImmutable::parse('2026-12-09');
            $a = $this->sheets()->forWeek($this->engineer, $wednesday);
            $b = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07'));
            $c = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-13'));

            $this->assertSame($a->id, $b->id);
            $this->assertSame($a->id, $c->id);
            $this->assertSame('2026-12-07', $a->week_start->toDateString());
        });
    }

    public function test_time_is_totalled_and_the_edges_of_a_day_and_a_week_hold(): void
    {
        $this->inOrg(function () {
            $sheet = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07'));
            $this->sheets()->addEntry($sheet, $this->engineer, '2026-12-07', 90, TimesheetActivity::Support, null, null, null);
            $this->sheets()->addEntry($sheet, $this->engineer, '2026-12-08', 45, TimesheetActivity::Maintenance, null, null, 'Fans');
            $this->assertSame(135, $sheet->refresh()->total_minutes);

            foreach ([['2026-12-14', 30, 'not in the week'], ['2026-12-07', 0, 'between 1 minute'], ['2026-12-07', 24 * 60, 'more than 24 hours']] as [$day, $minutes, $words]) {
                try {
                    $this->sheets()->addEntry($sheet->refresh(), $this->engineer, $day, $minutes, TimesheetActivity::Other, null, null, null);
                    $this->fail("expected a refusal: {$words}");
                } catch (GovernanceRefused $e) {
                    $this->assertStringContainsString($words, $e->getMessage());
                }
            }

            $this->assertSame(135, $sheet->refresh()->total_minutes);
        });
    }

    public function test_someone_else_cannot_keep_your_sheet_and_an_empty_sheet_cannot_be_submitted(): void
    {
        $this->inOrg(function () {
            $sheet = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07'));

            try {
                $this->sheets()->submit($sheet, $this->engineer);
                $this->fail('no time, no submission');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('no time', $e->getMessage());
            }

            $this->expectException(GovernanceRefused::class);
            $this->sheets()->addEntry($sheet, $this->consultant, '2026-12-07', 30, TimesheetActivity::Support, null, null, null);
        });
    }

    public function test_the_person_cannot_approve_their_own_week_and_an_approved_week_is_locked(): void
    {
        $this->inOrg(function () {
            $sheet = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07'));
            $entry = $this->sheets()->addEntry($sheet, $this->engineer, '2026-12-07', 480, TimesheetActivity::Support, null, null, null);
            $this->sheets()->submit($sheet->refresh(), $this->engineer);

            try {
                $this->sheets()->decide($sheet->refresh(), $this->engineer, true, null);
                $this->fail('nobody approves their own time');
            } catch (GovernanceRefused) {
                $this->assertSame(TimesheetStatus::Submitted, $sheet->refresh()->status);
            }

            $this->assertSame(TimesheetStatus::Approved, $this->sheets()->decide($sheet->refresh(), $this->executive, true, null)->status);

            foreach ([fn () => $this->sheets()->addEntry($sheet->refresh(), $this->engineer, '2026-12-08', 30, TimesheetActivity::Support, null, null, null), fn () => $this->sheets()->removeEntry($sheet->refresh(), $this->engineer, $entry)] as $try) {
                try {
                    $try();
                    $this->fail('an approved timesheet is locked');
                } catch (GovernanceRefused $e) {
                    $this->assertStringContainsString('locked', $e->getMessage());
                }
            }
        });
    }

    public function test_a_sheet_sent_back_needs_a_reason_and_can_be_corrected_and_resubmitted(): void
    {
        $this->inOrg(function () {
            $sheet = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07'));
            $this->sheets()->addEntry($sheet, $this->engineer, '2026-12-07', 60, TimesheetActivity::Support, null, null, null);
            $this->sheets()->submit($sheet->refresh(), $this->engineer);

            try {
                $this->sheets()->decide($sheet->refresh(), $this->executive, false, ' ');
                $this->fail('say what needs correcting');
            } catch (GovernanceRefused) {
                $this->assertSame(TimesheetStatus::Submitted, $sheet->refresh()->status);
            }

            $this->assertSame(TimesheetStatus::Rejected, $this->sheets()->decide($sheet->refresh(), $this->executive, false, 'Missing Tuesday.')->status);
            $this->sheets()->addEntry($sheet->refresh(), $this->engineer, '2026-12-08', 60, TimesheetActivity::Support, null, null, null);
            $this->assertSame(TimesheetStatus::Submitted, $this->sheets()->submit($sheet->refresh(), $this->engineer)->status);
        });
    }

    public function test_utilisation_counts_only_approved_time_against_the_capacity_of_the_weeks(): void
    {
        $this->inOrg(function () {
            // Two weeks, capacity 2,400 minutes each. One week approved at 1,200 minutes, the other still waiting at 600.
            $approved = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07'));
            $this->sheets()->addEntry($approved, $this->engineer, '2026-12-07', 600, TimesheetActivity::Support, null, null, null);
            $this->sheets()->addEntry($approved->refresh(), $this->engineer, '2026-12-08', 600, TimesheetActivity::Maintenance, null, null, null);
            $this->sheets()->submit($approved->refresh(), $this->engineer);
            $this->sheets()->decide($approved->refresh(), $this->executive, true, null);

            $waiting = $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-14'));
            $this->sheets()->addEntry($waiting, $this->engineer, '2026-12-14', 600, TimesheetActivity::Support, null, null, null);
            $this->sheets()->submit($waiting->refresh(), $this->engineer);

            $u = app(Utilisation::class)->forPeriod(CarbonImmutable::parse('2026-12-07'), CarbonImmutable::parse('2026-12-20'));

            $this->assertSame(2, $u['weeks']);
            $this->assertSame(1200, $u['approved']);
            $this->assertSame(600, $u['pending']);
            $this->assertSame(4800, $u['people'][0]['capacity']);
            $this->assertSame(25, $u['people'][0]['percent']);
            $this->assertSame(['support' => 600, 'maintenance' => 600], $u['by_activity']);
        });
    }

    // ---- contracts ---------------------------------------------------------------------------------------------------

    public function test_a_contract_is_a_draft_until_activated_and_cannot_be_edited_once_it_has_ended(): void
    {
        $contract = $this->contract();

        $this->inOrg(function () use ($contract) {
            $this->assertSame(ContractStatus::Draft, $contract->status);
            $this->assertSame(1000050, $contract->monthly_fee_cents);
            $this->assertSame(ContractStatus::Active, app(Contracts::class)->activate($contract, $this->admin)->status);

            try {
                app(Contracts::class)->terminate($contract->refresh(), $this->admin, ' ');
                $this->fail('say why it is ending');
            } catch (GovernanceRefused) {
                $this->assertSame(ContractStatus::Active, $contract->refresh()->status);
            }

            app(Contracts::class)->terminate($contract->refresh(), $this->admin, 'Supplier closed down.');

            $this->expectException(GovernanceRefused::class);
            app(Contracts::class)->setLevels($contract->refresh(), $this->admin, ['response' => ['target' => '90']]);
        });
    }

    public function test_credits_are_whole_points_missed_times_the_rate_never_over_the_cap_and_nothing_without_data(): void
    {
        $contract = $this->contract(['monthly_fee' => '10000']);

        $this->inOrg(function () use ($contract) {
            app(Contracts::class)->setLevels($contract, $this->admin, [
                'response' => ['target' => '95', 'credit' => '2', 'cap' => '10'],
                'resolution' => ['target' => '90', 'credit' => '2', 'cap' => '10'],
                'availability' => ['target' => '99.5', 'credit' => '5', 'cap' => '20'],
            ]);

            // Response 91.2 against 95: 3.8 points, counted up to 4, times 2% = 8% of R10 000. Resolution 99: met. Availability: no data.
            $lines = collect(app(Contracts::class)->credits($contract->refresh(), ['response' => 91.2, 'resolution' => 99.0, 'availability' => null]))->keyBy('metric');
            $this->assertSame(4, $lines['response']['missed_points']);
            $this->assertSame(80000, $lines['response']['credit_cents']);
            $this->assertSame(0, $lines['resolution']['credit_cents']);
            $this->assertSame('Target met.', $lines['resolution']['note']);
            $this->assertSame(0, $lines['availability']['credit_cents']);
            $this->assertNull($lines['availability']['attained']);

            // Resolution 60 against 90: 30 points at 2% would be 60%, held to the 10% cap.
            $capped = collect(app(Contracts::class)->credits($contract->refresh(), ['response' => 100, 'resolution' => 60.0, 'availability' => 100]))->keyBy('metric');
            $this->assertSame(100000, $capped['resolution']['credit_cents']);
        });
    }

    public function test_a_target_outside_zero_to_one_hundred_is_refused(): void
    {
        $contract = $this->contract();

        $this->inOrg(function () use ($contract) {
            $this->expectException(GovernanceRefused::class);
            app(Contracts::class)->setLevels($contract, $this->admin, ['response' => ['target' => '101']]);
        });
    }

    public function test_renewals_are_listed_inside_the_notice_period_only(): void
    {
        $soon = $this->contract(['title' => 'Ends soon', 'ends_on' => '2027-01-20', 'renewal_notice_days' => 60]);
        $later = $this->contract(['title' => 'Ends later', 'ends_on' => '2027-06-30', 'renewal_notice_days' => 30]);

        $this->inOrg(function () use ($soon, $later) {
            app(Contracts::class)->activate($soon, $this->admin);
            app(Contracts::class)->activate($later, $this->admin);

            $due = app(Contracts::class)->renewalsDue(CarbonImmutable::parse('2026-12-07'));

            $this->assertSame([$soon->id], $due->map(fn ($row) => $row['contract']->id)->all());
            $this->assertSame(44, $due->first()['days_left']);
        });
    }

    public function test_the_contract_after_its_end_date_expires_once(): void
    {
        $contract = $this->contract(['starts_on' => '2025-01-01', 'ends_on' => '2026-06-30']);

        $this->inOrg(function () use ($contract) {
            app(Contracts::class)->activate($contract, $this->admin);
            $this->assertSame(1, app(Contracts::class)->expireOverdue(CarbonImmutable::parse('2026-12-07')));
            $this->assertSame(0, app(Contracts::class)->expireOverdue(CarbonImmutable::parse('2026-12-07')));
            $this->assertSame(ContractStatus::Expired, $contract->refresh()->status);
        });
    }

    public function test_another_company_cannot_open_the_contract_or_the_timesheet(): void
    {
        $contract = $this->contract();
        $sheet = $this->inOrg(fn () => $this->sheets()->forWeek($this->engineer, CarbonImmutable::parse('2026-12-07')));
        [$otherTeam] = $this->company('Globex');
        $other = $this->member($otherTeam, Role::SystemAdministrator);

        $this->actingAs($other)->get(route('contracts.show', $contract))->assertNotFound();
        $this->actingAs($other)->get(route('timesheets.show', $sheet))->assertNotFound();
    }
}
