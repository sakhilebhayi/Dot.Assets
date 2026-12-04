<?php

namespace Tests\Feature\Operations;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\MaintenancePlan;
use App\Models\WorkOrder;
use App\Notifications\SupportNotice;
use App\Services\Maintenance\Maintenance;
use App\Services\Maintenance\MaintenanceRefused;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class MaintenanceTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    private Maintenance $maintenance;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        $this->maintenance = app(Maintenance::class);
        $this->asset = $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager));
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    private function plan(array $overrides = []): MaintenancePlan
    {
        return $this->inOrg(fn () => $this->maintenance->createPlan($this->admin, array_merge(['name' => 'Service the generator', 'asset_id' => $this->asset->id, 'interval_days' => 30, 'next_due_on' => '2026-12-07'], $overrides)));
    }

    public function test_a_plan_names_one_asset_or_one_category_and_a_sane_interval(): void
    {
        $this->inOrg(function () {
            foreach ([['asset_id' => null, 'asset_category_id' => null], ['asset_id' => $this->asset->id, 'asset_category_id' => 1], ['interval_days' => 0], ['interval_days' => 4000]] as $bad) {
                try {
                    $this->maintenance->createPlan($this->admin, array_merge(['name' => 'x', 'asset_id' => $this->asset->id, 'interval_days' => 10], $bad));
                    $this->fail('refused');
                } catch (MaintenanceRefused) {
                    $this->addToAssertionCount(1);
                }
            }
        });
    }

    public function test_a_due_plan_makes_one_work_order_and_moves_on_by_its_interval(): void
    {
        $plan = $this->plan();

        $made = $this->inOrg(fn () => $this->maintenance->generateDue(CarbonImmutable::parse('2026-12-07')));

        $this->assertSame(1, $made);
        $order = $this->inOrg(fn () => WorkOrder::query()->firstOrFail());
        $this->assertSame('WO-000001', $order->reference);
        $this->assertSame('2026-12-07', $order->due_on->toDateString());
        $this->assertSame('2027-01-06', $plan->fresh()->next_due_on->toDateString());
        $this->assertTrue(AuditEntry::query()->where('organisation_id', $this->team->id)->where('action', 'maintenance.work_order_raised')->exists());

        // Run again the same day: nothing new, and an open order of the same plan is never doubled.
        $this->assertSame(0, $this->inOrg(fn () => $this->maintenance->generateDue(CarbonImmutable::parse('2026-12-07'))));
    }

    public function test_missed_cycles_make_one_order_for_the_oldest_missed_date_and_land_on_the_next_future_date(): void
    {
        $plan = $this->plan(['next_due_on' => '2026-09-01', 'interval_days' => 30]);

        $this->assertSame(1, $this->inOrg(fn () => $this->maintenance->generateDue(CarbonImmutable::parse('2026-12-07'))));

        $this->assertSame('2026-09-01', $this->inOrg(fn () => WorkOrder::query()->firstOrFail())->due_on->toDateString());
        // 1 Sept plus 30-day steps: 1 Oct, 31 Oct, 30 Nov, 30 Dec. The first one after today is 30 Dec.
        $this->assertSame('2026-12-30', $plan->fresh()->next_due_on->toDateString());
    }

    public function test_an_archived_asset_gets_no_work_order(): void
    {
        $this->plan();
        $this->asset->forceFill(['archived_at' => now()])->save();

        $this->assertSame(0, $this->inOrg(fn () => $this->maintenance->generateDue(CarbonImmutable::parse('2026-12-07'))));
    }

    public function test_a_work_order_goes_open_started_done_and_completing_it_records_the_plan_and_the_cost(): void
    {
        $plan = $this->plan();
        $this->inOrg(fn () => $this->maintenance->generateDue(CarbonImmutable::parse('2026-12-07')));
        $order = $this->inOrg(fn () => WorkOrder::query()->firstOrFail());

        $this->inOrg(function () use ($order) {
            $this->maintenance->start($this->engineer, $order);
            $this->assertSame(WorkOrder::IN_PROGRESS, $order->fresh()->status);
            $this->assertSame($this->engineer->id, $order->fresh()->assigned_to);

            $this->maintenance->complete($this->engineer, $order->fresh(), 125000, 'Replaced the filter.', '2026-12-07');
        });

        $done = $this->inOrg(fn () => $order->fresh());
        $this->assertSame(WorkOrder::DONE, $done->status);
        $this->assertSame(125000, (int) $done->cost_cents);
        $this->assertSame('2026-12-07', $plan->fresh()->last_done_on->toDateString());

        $this->expectException(MaintenanceRefused::class);
        $this->inOrg(fn () => $this->maintenance->complete($this->engineer, $order->fresh(), null, null));
    }

    public function test_completion_cannot_be_dated_in_the_future_and_cancelling_needs_a_reason(): void
    {
        $order = $this->inOrg(fn () => $this->maintenance->raise($this->desk, ['asset_id' => $this->asset->id, 'title' => 'Check the aircon', 'due_on' => '2026-12-09']));

        $this->inOrg(function () use ($order) {
            try {
                $this->maintenance->complete($this->engineer, $order, null, null, '2026-12-20');
                $this->fail('future');
            } catch (MaintenanceRefused) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->maintenance->cancel($this->desk, $order, '  ');
                $this->fail('reason');
            } catch (MaintenanceRefused) {
                $this->addToAssertionCount(1);
            }

            $this->maintenance->cancel($this->desk, $order, 'Asset replaced.');
        });

        $this->assertSame(WorkOrder::CANCELLED, $this->inOrg(fn () => $order->fresh())->status);
    }

    public function test_only_someone_who_can_do_the_work_may_be_assigned_and_they_are_told(): void
    {
        Notification::fake();

        $this->inOrg(function () {
            $order = $this->maintenance->raise($this->desk, ['asset_id' => $this->asset->id, 'title' => 'Inspect', 'due_on' => '2026-12-09', 'assigned_to' => $this->engineer->id]);
            $this->assertSame($this->engineer->id, $order->assigned_to);

            try {
                $this->maintenance->assign($this->desk, $order, $this->requester);
                $this->fail('read-only person');
            } catch (MaintenanceRefused) {
                $this->addToAssertionCount(1);
            }
        });

        Notification::assertSentTo($this->engineer, SupportNotice::class, fn ($n) => $n->type === 'maintenance.assigned');
    }

    public function test_numbers_have_no_gaps_and_overdue_work_is_counted(): void
    {
        $this->inOrg(function () {
            $a = $this->maintenance->raise($this->desk, ['asset_id' => $this->asset->id, 'title' => 'A', 'due_on' => '2026-12-01']);
            $b = $this->maintenance->raise($this->desk, ['asset_id' => $this->asset->id, 'title' => 'B', 'due_on' => '2026-12-20']);

            $this->assertSame(['WO-000001', 'WO-000002'], [$a->reference, $b->reference]);
            $this->assertSame(1, $this->maintenance->overdueCount(CarbonImmutable::parse('2026-12-07')));
        });
    }

    public function test_another_organisation_sees_none_of_it(): void
    {
        $this->plan();
        $this->inOrg(fn () => $this->maintenance->generateDue(CarbonImmutable::parse('2026-12-07')));
        [$otherTeam] = $this->company('Globex');

        $this->assertSame(0, $this->inOrg(fn () => MaintenancePlan::query()->count(), $otherTeam));
        $this->assertSame(0, $this->inOrg(fn () => WorkOrder::query()->count(), $otherTeam));
        $this->assertSame(1, $this->inOrg(fn () => WorkOrder::query()->count()));
    }
}
