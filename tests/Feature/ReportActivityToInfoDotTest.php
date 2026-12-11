<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Asset;
use App\Services\Maintenance\Maintenance;
use App\Services\Register\AssetChanges;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/**
 * Digital office O5: each organisation linked to InfoDot gets one complete report of what waits in its Dot.Assets register (work orders
 * overdue or due within a week, support calls past or near their time, approvals waiting) with its card figures, read inside its own scope.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '77777777-7777-4777-8777-777777777777';

    private const ENGINEER = '66666666-6666-4666-8666-666666666666';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        $this->team->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'assets', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    private function asset(): Asset
    {
        return $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager), ['description' => 'Standby generator']);
    }

    public function test_due_work_late_calls_and_waiting_approvals_are_reported_to_the_right_people(): void
    {
        $this->engineer->forceFill(['infodot_user_uuid' => self::ENGINEER])->save();
        $asset = $this->asset();
        $maintenance = app(Maintenance::class);
        [$late, $soon] = $this->inOrg(fn () => [
            $maintenance->raise($this->admin, ['asset_id' => $asset->id, 'title' => 'Service the generator', 'due_on' => '2026-12-03', 'assigned_to' => $this->engineer->id]),
            $maintenance->raise($this->admin, ['asset_id' => $asset->id, 'title' => 'Check the fuel', 'due_on' => '2026-12-10']),
        ]);
        $this->inOrg(fn () => $maintenance->raise($this->admin, ['asset_id' => $asset->id, 'title' => 'Next year', 'due_on' => '2027-02-01']));
        $finished = $this->inOrg(fn () => $maintenance->raise($this->admin, ['asset_id' => $asset->id, 'title' => 'Done already', 'due_on' => '2026-12-01']));
        $this->inOrg(fn () => $maintenance->complete($this->admin, $finished, null, null, '2026-12-02'));

        $this->at('2026-12-07 08:30');
        $call = $this->logCall();
        $this->logCall(null, ['title' => 'Logged later']);
        $waiting = $this->inOrg(fn () => app(AssetChanges::class)->create($this->admin, ['description' => 'New laptop', 'acquisition_cost_cents' => 1500000, 'current_value_cents' => 1500000])->approvals()->firstOrFail());

        $this->at('2026-12-07 11:45');
        $this->artisan('assets:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $items = collect($report['items'])->keyBy('id');
        $this->assertEqualsCanonicalizing(['work-'.$late->id, 'work-'.$soon->id, 'call-'.$call->id, 'call-'.($call->id + 1), 'approval-'.$waiting->id], $items->keys()->all(),
            'Not the work order due next year or the one already done');

        $work = $items['work-'.$late->id];
        $this->assertSame(['overdue', 'high', 'person', self::ENGINEER, '2026-12-03'], [$work['kind'], $work['priority'], $work['audience'], $work['person'], $work['due']]);
        $this->assertSame($late->reference.': Service the generator ('.$asset->asset_number.')', $work['title']);
        $this->assertSame(['due_soon', 'approvers'], [$items['work-'.$soon->id]['kind'], $items['work-'.$soon->id]['audience']]);

        $support = $items['call-'.$call->id];
        $this->assertSame(['overdue', 'approvers'], [$support['kind'], $support['audience']]);
        $this->assertStringEndsWith(', now late', $support['what']);
        $this->assertSame('approval', $items['approval-'.$waiting->id]['kind']);

        $figures = collect($report['summary'])->pluck('count', 'label')->all();
        $this->assertSame(['Work orders overdue' => 1, 'Support calls past their time' => 2, 'Approvals waiting' => 1, 'Maintenance due this week' => 1], $figures);
    }

    public function test_another_organisations_register_is_never_in_the_report(): void
    {
        [$other] = $this->company('Other Ltd');
        $this->logCall(null, ['title' => 'Ours']);
        $this->at('2026-12-07 23:00');

        $this->artisan('assets:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked organisation is reported');
        $this->assertNull($other->fresh()->infodot_team_uuid);
        $this->assertSame(1, collect($this->reports[0]['summary'])->firstWhere('label', 'Support calls past their time')['count']);

        $other->forceFill(['infodot_team_uuid' => (string) Str::uuid()])->save();
        $this->reports = [];
        $this->artisan('assets:report-activity')->assertSuccessful();
        $empty = collect($this->reports)->firstWhere('company', $other->infodot_team_uuid);
        $this->assertSame([], $empty['items']);
        $this->assertSame([0, 0, 0, 0], collect($empty['summary'])->pluck('count')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('assets:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('assets:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'assets:report-activity'));
        $this->assertNotNull($event, 'assets:report-activity is scheduled');
        $this->assertSame('23 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
