<?php

namespace Tests\Feature\Operations;

use App\Models\AuditEntry;
use App\Models\AvailabilityProbe;
use App\Models\Outage;
use App\Services\Governance\QuarterlyReviews;
use App\Services\Operations\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class AvailabilityTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    private Availability $availability;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        $this->availability = app(Availability::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    private function probe(string $at): void
    {
        AvailabilityProbe::query()->create(['recorded_at' => CarbonImmutable::parse($at, 'UTC'), 'ok' => true, 'latency_ms' => 3, 'source' => 'heartbeat']);
    }

    private function outage(string $kind, string $from, ?string $to): Outage
    {
        return Outage::query()->create(['kind' => $kind, 'source' => 'manual', 'started_at' => CarbonImmutable::parse($from, 'UTC'), 'ended_at' => $to ? CarbonImmutable::parse($to, 'UTC') : null, 'summary' => 'x']);
    }

    public function test_with_no_heartbeat_there_is_no_figure_and_none_is_invented(): void
    {
        $figure = $this->availability->figure(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-12-01', 'UTC'));

        $this->assertNull($figure['percent']);
        $this->assertFalse($this->availability->hasProbes());
    }

    public function test_availability_is_one_minus_unplanned_downtime_over_measured_time(): void
    {
        $this->probe('2026-11-01 00:00');
        // A 30-day month is 43,200 minutes; 432 minutes down is 1%.
        $this->outage('unplanned', '2026-11-10 10:00', '2026-11-10 17:12');

        $figure = $this->availability->figure(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-12-01', 'UTC'));

        $this->assertSame(432, $figure['downtime_minutes']);
        $this->assertSame(43200, $figure['measured_minutes']);
        $this->assertEquals(99.0, $figure['percent']);
    }

    public function test_a_planned_outage_is_taken_out_of_both_sides_and_overlaps_are_counted_once(): void
    {
        $this->probe('2026-11-01 00:00');
        $this->outage('planned', '2026-11-05 00:00', '2026-11-05 06:00');
        $this->outage('unplanned', '2026-11-05 04:00', '2026-11-05 08:00'); // two hours of it fall inside the planned window
        $this->outage('unplanned', '2026-11-20 00:00', '2026-11-20 02:00');
        $this->outage('unplanned', '2026-11-20 01:00', '2026-11-20 03:00'); // overlaps the one before: three hours in all

        $figure = $this->availability->figure(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-12-01', 'UTC'));

        $this->assertSame(360, $figure['planned_minutes']);
        $this->assertSame(120 + 180, $figure['downtime_minutes']);
        $this->assertSame(43200 - 360, $figure['measured_minutes']);
    }

    public function test_the_measured_time_starts_at_the_first_heartbeat_so_an_unwatched_month_is_not_claimed(): void
    {
        $this->probe('2026-11-16 00:00');

        $figure = $this->availability->figure(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-12-01', 'UTC'));

        $this->assertSame(15 * 1440, $figure['measured_minutes']);
        $this->assertSame('2026-11-16', $figure['since']->toDateString());
        $this->assertEquals(100.0, $figure['percent']);
    }

    public function test_an_outage_still_open_runs_to_the_end_of_the_period(): void
    {
        $this->probe('2026-11-01 00:00');
        $this->outage('unplanned', '2026-11-30 00:00', null);

        $figure = $this->availability->figure(CarbonImmutable::parse('2026-11-01', 'UTC'), CarbonImmutable::parse('2026-12-01', 'UTC'));

        $this->assertSame(1440, $figure['downtime_minutes']);
    }

    public function test_a_gap_between_heartbeats_is_recorded_as_an_unplanned_outage_when_the_service_returns(): void
    {
        $this->availability->heartbeat(CarbonImmutable::parse('2026-12-01 10:00', 'UTC'));
        $this->availability->heartbeat(CarbonImmutable::parse('2026-12-01 10:05', 'UTC'));
        $this->assertSame(0, Outage::query()->count(), 'on time is not an outage');

        $this->availability->heartbeat(CarbonImmutable::parse('2026-12-01 11:00', 'UTC'));

        $outage = Outage::query()->firstOrFail();
        $this->assertSame(['unplanned', 'gap'], [$outage->kind, $outage->source]);
        $this->assertSame('2026-12-01 10:05', $outage->started_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-01 11:00', $outage->ended_at->format('Y-m-d H:i'));

        // A gap that a recorded planned window already covers is not recorded a second time.
        $this->outage('planned', '2026-12-02 00:00', '2026-12-02 06:00');
        $this->availability->heartbeat(CarbonImmutable::parse('2026-12-02 01:00', 'UTC'));
        $this->availability->heartbeat(CarbonImmutable::parse('2026-12-02 05:00', 'UTC'));
        $this->assertSame(2, Outage::query()->count());
    }

    public function test_old_heartbeats_are_folded_into_days_and_the_figures_do_not_change(): void
    {
        $now = CarbonImmutable::parse('2026-12-04 12:00', 'UTC');
        foreach (['2026-08-01 00:00', '2026-08-01 00:05', '2026-08-01 00:10', '2026-08-02 08:00', '2026-12-03 09:00', '2026-12-04 09:00'] as $at) {
            $this->probe($at);
        }
        AvailabilityProbe::query()->where('recorded_at', CarbonImmutable::parse('2026-08-01 00:05', 'UTC'))->update(['ok' => false, 'latency_ms' => 9]);
        $this->outage('unplanned', '2026-08-01 00:20', '2026-08-01 00:40');
        $before = $this->availability->figure(CarbonImmutable::parse('2026-08-01', 'UTC'), CarbonImmutable::parse('2026-09-01', 'UTC'));

        $this->assertSame(4, $this->availability->rollUp($now, 90, apply: false), 'a dry run counts and deletes nothing');
        $this->assertSame(6, AvailabilityProbe::query()->count());

        $this->assertSame(4, $this->availability->rollUp($now, 90));
        $this->assertSame(2, AvailabilityProbe::query()->count(), 'only the last 90 days of single probes are kept');
        $day = DB::table('availability_days')->where('day', '2026-08-01')->first();
        $this->assertSame(3, (int) $day->probes);
        $this->assertSame(1, (int) $day->failed);
        $this->assertSame(9, (int) $day->latency_max_ms);
        $this->assertSame(2, DB::table('availability_days')->count());

        $after = $this->availability->figure(CarbonImmutable::parse('2026-08-01', 'UTC'), CarbonImmutable::parse('2026-09-01', 'UTC'));
        $this->assertEquals($before, $after, 'availability comes from outages and the first sign of life, both kept');
        $this->assertTrue($this->availability->hasProbes());

        $this->assertSame(0, $this->availability->rollUp($now, 90), 'running it again changes nothing');
    }

    public function test_the_first_sign_of_life_ever_recorded_survives_the_roll_up(): void
    {
        $this->probe('2026-01-01 00:00');
        $this->probe('2026-12-04 09:00');

        $this->availability->rollUp(CarbonImmutable::parse('2026-12-04 12:00', 'UTC'), 90);

        $figure = $this->availability->figure(CarbonImmutable::parse('2026-01-01', 'UTC'), CarbonImmutable::parse('2026-02-01', 'UTC'));
        $this->assertSame('2026-01-01', $figure['since']->format('Y-m-d'), 'measured time still starts at the first heartbeat, not at the first one kept');
        $this->assertNotNull($figure['percent']);
    }

    public function test_recording_an_outage_by_hand_is_checked_and_audited(): void
    {
        $outage = $this->inOrg(fn () => $this->availability->record($this->admin, 'planned', CarbonImmutable::parse('2026-12-10 22:00', 'UTC'), CarbonImmutable::parse('2026-12-11 00:00', 'UTC'), 'Database upgrade'));
        $this->assertSame('planned', $outage->kind);

        foreach ([['kind' => 'sometimes'], ['summary' => '  '], ['to' => '2026-12-10 21:00']] as $bad) {
            try {
                $this->availability->record($this->admin, $bad['kind'] ?? 'planned', CarbonImmutable::parse('2026-12-10 22:00', 'UTC'), CarbonImmutable::parse($bad['to'] ?? '2026-12-11 00:00', 'UTC'), $bad['summary'] ?? 'x');
                $this->fail('refused');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'operations.outage_recorded')->exists()));
    }

    public function test_monthly_figures_run_oldest_first_and_the_review_quarter_uses_them(): void
    {
        $this->probe('2026-07-01 00:00');
        // Q3 2026 is 92 days = 132,480 minutes; 1,324.8 would be 1%, so take 1,325 minutes down: 99.0%...
        $this->outage('unplanned', '2026-08-10 00:00', '2026-08-10 22:05');

        $months = $this->availability->monthly(3, CarbonImmutable::parse('2026-09-15', 'UTC'));
        $this->assertSame(['2026-07', '2026-08', '2026-09'], array_column($months, 'month'));
        $this->assertSame(1325, $months[1]['downtime_minutes']);

        $m = $this->inOrg(fn () => app(QuarterlyReviews::class)->compute(2026, 3));
        $this->assertSame(1325, $m['availability']['downtime_minutes']);
        $this->assertEqualsWithDelta(98.999, $m['availability']['percent'], 0.01);
        $this->assertNotNull($m['trend']['availability']);
    }
}
