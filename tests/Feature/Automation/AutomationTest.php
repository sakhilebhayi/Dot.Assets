<?php

namespace Tests\Feature\Automation;

use App\Enums\Role;
use App\Models\AuditEntry;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\ImportBatch;
use App\Models\ImportSource;
use App\Models\NotificationDelivery;
use App\Models\RoleAssignment;
use App\Models\SlaReview;
use App\Models\WebhookEndpoint;
use App\Notifications\SupportNotice;
use App\Services\Automation\Automation;
use App\Services\Automation\AutomationCatalogue;
use App\Services\Automation\AutomationRefused;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** The automation engine (P10, spec section 44): a fixed catalogue, one voice per period, a dry run that changes nothing, a breaker, and nothing that can loop. */
class AutomationTest extends TestCase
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

    private function engine(): Automation
    {
        return app(Automation::class);
    }

    private function rule(string $key, array $with = []): AutomationRule
    {
        $this->inOrg(fn () => $this->engine()->install($this->admin));
        $rule = $this->inOrg(fn () => AutomationRule::query()->where('check_key', $key)->firstOrFail());

        return $this->inOrg(fn () => $this->engine()->update($this->admin, $rule, $with['active'] ?? true, $with['threshold'] ?? $rule->threshold, $with['param'] ?? $rule->param));
    }

    private function failedImport(): ImportBatch
    {
        return $this->inOrg(fn () => ImportBatch::query()->create([
            'kind' => 'asset_register', 'status' => 'failed', 'original_name' => 'x.csv', 'stored_path' => '', 'file_hash' => str_repeat('a', 64), 'size_bytes' => 10, 'format' => 'csv', 'uploaded_by' => $this->assetManager->id,
        ]));
    }

    private function runDue(?CarbonImmutable $now = null): int
    {
        return $this->engine()->runDue($now ?? CarbonImmutable::now());
    }

    public function test_installing_makes_every_rule_in_the_catalogue_once_and_switched_off(): void
    {
        $this->assertSame(count(AutomationCatalogue::CHECKS), $this->inOrg(fn () => $this->engine()->install($this->admin)));
        $this->assertSame(0, $this->inOrg(fn () => $this->engine()->install($this->admin)));
        $this->assertSame(0, $this->inOrg(fn () => AutomationRule::query()->where('active', true)->count()));
        $this->assertSame(1, $this->inOrg(fn () => AuditEntry::query()->where('action', 'automation.installed')->count()));
        $this->assertSame(['daily', 'weekly', 'monthly', 'quarterly'], collect(AutomationCatalogue::CHECKS)->pluck('every')->unique()->values()->all());
    }

    public function test_a_rule_holds_only_a_switch_a_threshold_and_a_sane_number(): void
    {
        $rule = $this->rule('overdue_incidents', ['active' => false]);

        foreach ([['threshold' => -1], ['threshold' => 20000], ['param' => 0], ['param' => 4000]] as $bad) {
            try {
                $this->inOrg(fn () => $this->engine()->update($this->admin, $rule, true, $bad['threshold'] ?? 1, $bad['param'] ?? 3));
                $this->fail('refused');
            } catch (AutomationRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertFalse($rule->fresh()->active);
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'automation.rule_updated')->exists()));
    }

    public function test_a_failed_import_is_told_once_to_the_people_who_run_imports_and_not_again_that_day(): void
    {
        Notification::fake();
        $this->failedImport();
        $this->rule('failed_imports');

        $this->assertSame(1, $this->runDue());
        Notification::assertSentTo($this->assetManager, SupportNotice::class, fn (SupportNotice $n) => $n->type === 'automation.report' && str_contains($n->message, 'One import failed'));
        Notification::assertNotSentTo($this->requester, SupportNotice::class);

        // The same day, again and again: the day is already spoken for.
        $this->assertSame(0, $this->runDue());
        $this->assertSame(0, $this->runDue(CarbonImmutable::now()->addHours(5)));
        $this->assertSame(1, $this->inOrg(fn () => AutomationRun::query()->where('dry_run', false)->count()));

        // The next day it speaks again.
        $this->assertSame(1, $this->runDue(CarbonImmutable::now()->addDay()));
        $this->assertSame(2, $this->inOrg(fn () => AutomationRun::query()->where('dry_run', false)->count()));
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'automation.ran')->exists()));
    }

    public function test_integrations_in_trouble_are_told_to_the_people_who_manage_integrations(): void
    {
        Notification::fake();
        $this->inOrg(function () {
            WebhookEndpoint::query()->create(['name' => 'Finance', 'url' => 'https://hooks.example.com/x', 'secret' => 's', 'events' => ['asset.created'], 'active' => false, 'disabled_reason' => 'Switched off after 10 failed deliveries in a row.', 'created_by' => $this->admin->id]);
            ImportSource::query()->create(['name' => 'ERP', 'driver' => 'https', 'kind' => 'asset_register', 'url' => 'https://erp.example.com/x.csv', 'frequency' => 'daily', 'last_status' => 'failed', 'last_run_at' => now(), 'created_by' => $this->admin->id]);
        });
        $this->rule('integrations_health');

        $this->runDue();

        $run = $this->inOrg(fn () => AutomationRun::query()->firstOrFail());
        $this->assertSame(2, $run->found);
        Notification::assertSentTo($this->admin, SupportNotice::class, fn (SupportNotice $n) => $n->type === 'automation.report' && str_contains($n->message, '1 webhooks switched off') && str_contains($n->message, '1 import sources failed'));
        Notification::assertNotSentTo($this->assetManager, SupportNotice::class);
    }

    public function test_failed_texts_of_another_company_are_never_counted_in_this_ones_integrations_check(): void
    {
        Notification::fake();
        [$otherTeam] = $this->company('Other Ltd');
        NotificationDelivery::query()->create(['organisation_id' => $otherTeam->id, 'type' => 'support.sla_breach', 'channel' => 'sms', 'status' => 'failed', 'error' => 'x', 'created_at' => now()]);
        $this->rule('integrations_health');

        $this->runDue();

        $run = $this->inOrg(fn () => AutomationRun::query()->firstOrFail());
        $this->assertSame(0, $run->found, 'another company\'s failed text was counted here');
    }

    public function test_below_the_threshold_nobody_is_told_but_the_run_is_recorded(): void
    {
        Notification::fake();
        $this->failedImport();
        $this->rule('failed_imports', ['threshold' => 3]);

        $this->runDue();

        Notification::assertNothingSent();
        $run = $this->inOrg(fn () => AutomationRun::query()->firstOrFail());
        $this->assertSame('quiet', $run->status);
        $this->assertSame(1, $run->found);
        $this->assertSame(0, $run->told);
    }

    public function test_a_check_with_nothing_to_report_is_quiet_by_default(): void
    {
        Notification::fake();
        $this->rule('failed_imports');

        $this->runDue();

        Notification::assertNothingSent();
    }

    public function test_the_weekly_summary_always_speaks_to_the_people_who_read_dashboards(): void
    {
        Notification::fake();
        $this->asset('Router');
        $this->rule('management_summary');

        $this->runDue();

        Notification::assertSentTo($this->executive, SupportNotice::class, fn (SupportNotice $n) => str_contains($n->message, '1 assets in the register'));
        // Everyone with a role may read reports; nobody outside the company is told.
        Notification::assertSentTo($this->requester, SupportNotice::class);
        Notification::assertSentToTimes($this->executive, SupportNotice::class, 1);
    }

    public function test_a_dry_run_shows_the_answer_but_claims_nothing_sends_nothing_and_leaves_the_rule_alone(): void
    {
        Notification::fake();
        $this->failedImport();
        $rule = $this->rule('failed_imports');

        $run = $this->inOrg(fn () => $this->engine()->dryRun($this->admin, $rule));

        $this->assertTrue($run->dry_run);
        $this->assertSame('dry', $run->status);
        $this->assertNull($run->claim);
        $this->assertStringContainsString('would be told', (string) $run->summary);
        Notification::assertNothingSent();
        $this->assertNull($rule->fresh()->last_period);
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'automation.dry_run')->exists()));

        // A dry run twice is fine, and the real run still gets its day.
        $this->inOrg(fn () => $this->engine()->dryRun($this->admin, $rule));
        $this->assertSame(1, $this->runDue());
    }

    public function test_two_runs_at_the_same_moment_cannot_both_speak(): void
    {
        Notification::fake();
        $this->failedImport();
        $rule = $this->rule('failed_imports');

        // The second run finds the day already claimed (what a second server, or a retry, would meet).
        $this->inOrg(fn () => AutomationRun::query()->create(['rule_id' => $rule->id, 'check_key' => 'failed_imports', 'period_key' => CarbonImmutable::now()->format('Y-m-d'), 'claim' => CarbonImmutable::now()->format('Y-m-d'), 'dry_run' => false, 'status' => 'running', 'started_at' => now()]));

        $this->assertSame(0, $this->runDue());
        Notification::assertNothingSent();
    }

    public function test_a_rule_that_fails_three_runs_in_a_row_switches_itself_off(): void
    {
        $this->failedImport();
        $this->rule('failed_imports');
        $this->app->bind(AutomationCatalogue::class, fn () => new class extends AutomationCatalogue
        {
            public function evaluate(string $key, ?int $param, CarbonImmutable $now): array
            {
                throw new \RuntimeException('broken');
            }
        });
        $this->withoutExceptionHandling();
        Log::spy();

        foreach ([0, 1, 2] as $day) {
            $this->runDue(CarbonImmutable::now()->addDays($day));
        }

        $rule = $this->inOrg(fn () => AutomationRule::query()->where('check_key', 'failed_imports')->firstOrFail());
        $this->assertFalse($rule->active);
        $this->assertSame(3, $rule->failures);
        $this->assertSame(3, $this->inOrg(fn () => AutomationRun::query()->where('status', 'failed')->count()));
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'automation.switched_off')->exists()));
        // A failed run gives its day back, so the three attempts were possible on one day too.
        $this->assertSame(0, $this->inOrg(fn () => AutomationRun::query()->whereNotNull('claim')->count()));
    }

    public function test_a_rule_cannot_start_another_run_while_it_runs(): void
    {
        $this->failedImport();
        $rule = $this->rule('failed_imports');
        $holder = new \stdClass;
        $holder->result = null;
        $this->app->bind(AutomationCatalogue::class, fn () => new class($holder, $this->admin, $rule) extends AutomationCatalogue
        {
            public function __construct(private \stdClass $holder, private $admin, private $rule) {}

            public function evaluate(string $key, ?int $param, CarbonImmutable $now): array
            {
                try {
                    app(Automation::class)->dryRun($this->admin, $this->rule);
                    $this->holder->result = 'started';
                } catch (AutomationRefused) {
                    $this->holder->result = 'refused';
                }

                return ['found' => 0, 'summary' => 'x', 'url' => '/'];
            }
        });

        $this->runDue();

        $this->assertSame('refused', $holder->result);
    }

    public function test_the_quarterly_rule_makes_a_draft_review_for_the_quarter_that_ended_and_signs_nothing_off(): void
    {
        Notification::fake();
        $manager = $this->assetManager;
        $this->inOrg(fn () => $this->engine()->install($this->admin));
        $rule = $this->inOrg(fn () => AutomationRule::query()->where('check_key', 'review_pack')->firstOrFail());
        // The administrator may generate reviews; so may whoever switches it on.
        $this->inOrg(fn () => $this->engine()->update($this->admin, $rule, true, 0, null));

        $now = CarbonImmutable::parse('2027-01-04 07:00');
        $this->assertSame(1, $this->runDue($now));

        $review = $this->inOrg(fn () => SlaReview::query()->firstOrFail());
        $this->assertSame(2026, (int) $review->year);
        $this->assertSame(4, (int) $review->quarter);
        $this->assertSame('draft', $review->status->value);
        $this->assertNull($review->signed_off_at);
        Notification::assertSentTo($this->admin, SupportNotice::class, fn (SupportNotice $n) => str_contains($n->message, $review->reference));
        Notification::assertNotSentTo($this->engineer, SupportNotice::class);

        // Another run in the same quarter, even a forced one, never makes a second review.
        $this->assertSame(0, $this->runDue($now->addDays(3)));
        $this->assertSame(1, $this->inOrg(fn () => SlaReview::query()->count()));
        $this->assertNotNull($manager);
    }

    public function test_the_quarterly_rule_is_skipped_when_the_person_who_switched_it_on_may_no_longer_generate_reviews(): void
    {
        $this->inOrg(fn () => $this->engine()->install($this->admin));
        $rule = $this->inOrg(fn () => AutomationRule::query()->where('check_key', 'review_pack')->firstOrFail());
        $this->inOrg(fn () => $this->engine()->update($this->admin, $rule, true, 0, null));
        $this->inOrg(fn () => $rule->forceFill(['enabled_by' => $this->requester->id])->save());

        $this->runDue(CarbonImmutable::parse('2027-01-04 07:00'));

        $this->assertSame(0, $this->inOrg(fn () => SlaReview::query()->count()));
        $this->assertSame('skipped', $this->inOrg(fn () => AutomationRun::query()->firstOrFail()->status));

        $this->expectException(AutomationRefused::class);
        $this->inOrg(fn () => $this->engine()->update($this->requester, $rule->fresh(), true, 0, null));
    }

    public function test_every_period_key_is_stable_inside_its_period(): void
    {
        $a = CarbonImmutable::parse('2026-12-07 01:00');
        $b = CarbonImmutable::parse('2026-12-13 23:00');

        $this->assertSame('2026-12-07', AutomationCatalogue::period('daily', $a));
        $this->assertSame(AutomationCatalogue::period('weekly', $a), AutomationCatalogue::period('weekly', $b));
        $this->assertNotSame(AutomationCatalogue::period('weekly', $b), AutomationCatalogue::period('weekly', $b->addDay()));
        $this->assertSame('2026-12', AutomationCatalogue::period('monthly', $a));
        $this->assertSame('2026-Q4', AutomationCatalogue::period('quarterly', $a));
        $this->assertSame([2026, 4], AutomationCatalogue::lastQuarter(CarbonImmutable::parse('2027-01-04')));
        $this->assertSame([2026, 3], AutomationCatalogue::lastQuarter(CarbonImmutable::parse('2026-10-01')));
    }

    public function test_rules_of_one_company_never_speak_to_or_read_another(): void
    {
        Notification::fake();
        [$team2, $owner2] = $this->company('Globex');
        $this->failedImport();
        $this->rule('failed_imports');
        $this->assertSame(0, $this->inOrg(fn () => AutomationRule::query()->count()) - count(AutomationCatalogue::CHECKS));
        $this->assertSame(0, $this->inOrg(fn () => AutomationRule::query()->count(), $team2));

        $this->runDue();

        Notification::assertNotSentTo($owner2, SupportNotice::class);
        $this->assertSame(0, $this->inOrg(fn () => AutomationRun::query()->count(), $team2));
    }

    public function test_the_pages_work_for_who_may_use_them_and_refuse_everyone_else(): void
    {
        $this->actingAs($this->admin)->get(route('automation.index'))->assertOk()->assertSee('Make the rules');
        $this->actingAs($this->admin)->post(route('automation.install'))->assertRedirect(route('automation.index'));
        $rule = $this->inOrg(fn () => AutomationRule::query()->where('check_key', 'overdue_incidents')->firstOrFail());

        $this->actingAs($this->admin)->get(route('automation.index'))->assertOk()->assertSee('Incidents still open')->assertSee('Try it now');
        $this->actingAs($this->admin)->put(route('automation.update', $rule), ['threshold' => 2, 'param' => 5, 'active' => 1])->assertRedirect(route('automation.index'));
        $this->assertSame([true, 2, 5], [$rule->fresh()->active, $rule->fresh()->threshold, $rule->fresh()->param]);
        $this->actingAs($this->admin)->put(route('automation.update', $rule), ['threshold' => 2, 'param' => 9999])->assertSessionHasErrors('automation');
        $this->actingAs($this->admin)->post(route('automation.dry-run', $rule))->assertRedirect(route('automation.index'))->assertSessionHas('status');
        $this->actingAs($this->admin)->get(route('automation.index'))->assertOk()->assertSee('Dry run');

        // The service desk and an auditor may read; only people with the manage permission change anything.
        foreach ([$this->desk, $this->auditor] as $who) {
            $this->actingAs($who)->get(route('automation.index'))->assertOk()->assertDontSee('Try it now');
            $this->actingAs($who)->put(route('automation.update', $rule), ['threshold' => 1, 'active' => 1])->assertForbidden();
            $this->actingAs($who)->post(route('automation.dry-run', $rule))->assertForbidden();
            $this->actingAs($who)->post(route('automation.install'))->assertForbidden();
        }

        $this->actingAs($this->requester)->get(route('automation.index'))->assertForbidden();
        $this->assertSame(Role::AssetManager, $this->inOrg(fn () => RoleAssignment::query()->where('user_id', $this->assetManager->id)->firstOrFail()->role));
    }
}
