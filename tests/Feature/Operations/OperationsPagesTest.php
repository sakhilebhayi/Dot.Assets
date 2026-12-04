<?php

namespace Tests\Feature\Operations;

use App\Enums\Role;
use App\Jobs\RunBackup;
use App\Jobs\RunRestoreTest;
use App\Models\AuditEntry;
use App\Models\MaintenancePlan;
use App\Models\NotificationPreference;
use App\Models\NotificationRule;
use App\Models\Outage;
use App\Models\RetentionSetting;
use App\Models\SecurityEvent;
use App\Models\StorageQuota;
use App\Models\Team;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Maintenance\Maintenance;
use App\Services\Notifications\NoticeCatalogue;
use App\Services\Security\Sessions;
use App\Support\Cents;
use App\Support\CurrentOrganisation;
use Dot\SsoClient\Support\Sso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class OperationsPagesTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    public function test_the_operations_pages_open_for_the_administrator_and_say_what_is_paused(): void
    {
        config(['dot_cron.essential_only' => true]);

        foreach (['operations.index', 'operations.availability', 'operations.storage', 'operations.capacity', 'operations.backups', 'operations.notifications', 'operations.settings', 'operations.security', 'account.notifications', 'maintenance.index'] as $route) {
            $this->actingAs($this->admin)->get(route($route))->assertOk();
        }

        $this->actingAs($this->admin)->get(route('operations.index'))->assertSee('Database backup and restore test')->assertSee('paused until the owner switches everything on');
        $this->actingAs($this->admin)->get(route('operations.backups'))->assertSee('The nightly backup is switched off')->assertSee('not a safe copy');
        $this->actingAs($this->admin)->get(route('operations.availability'))->assertSee('No heartbeat has been recorded yet');
        $this->actingAs($this->admin)->get(route('operations.capacity'))->assertSee('No snapshot yet');
    }

    public function test_each_door_names_its_permission(): void
    {
        // The executive may see operations but not change them; the auditor may read the security log but not end a session; a requester has no operations.
        $this->actingAs($this->executive)->get(route('operations.index'))->assertOk();
        $this->actingAs($this->executive)->get(route('operations.settings'))->assertForbidden();
        $this->actingAs($this->executive)->post(route('operations.backups.take'))->assertForbidden();
        $this->actingAs($this->executive)->get(route('operations.security'))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('operations.security'))->assertOk();
        $this->actingAs($this->auditor)->post(route('operations.security.end', str_repeat('a', 40)))->assertForbidden();
        $this->actingAs($this->requester)->get(route('operations.index'))->assertForbidden();
        $this->actingAs($this->requester)->put(route('operations.storage.quota'), ['quota_gb' => 1])->assertForbidden();
        $this->actingAs($this->requester)->get(route('account.notifications'))->assertOk();
    }

    public function test_an_outage_is_recorded_and_closed_from_the_page_and_audited(): void
    {
        $this->actingAs($this->admin)->post(route('operations.outages.store'), ['kind' => 'unplanned', 'started_at' => '2026-12-06T08:00', 'summary' => 'Host restarted'])->assertRedirect();
        $outage = Outage::query()->firstOrFail();
        // Typed in the organisation's time zone (UTC+2), stored as the instant it is.
        $this->assertSame('2026-12-06 06:00', $outage->started_at->format('Y-m-d H:i'));

        $this->actingAs($this->admin)->post(route('operations.outages.close', $outage), ['ended_at' => '2026-12-06T09:30'])->assertRedirect();
        $this->assertSame('2026-12-06 07:30', $outage->fresh()->ended_at->format('Y-m-d H:i'));
        $this->actingAs($this->admin)->get(route('operations.availability'))->assertSee('Host restarted');
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'operations.outage_closed')->exists()));

        $this->actingAs($this->admin)->post(route('operations.outages.store'), ['kind' => 'planned', 'started_at' => '2026-12-06T08:00', 'ended_at' => '2026-12-06T07:00', 'summary' => 'x'])->assertSessionHasErrors('operations');
    }

    public function test_the_quota_and_the_retention_periods_are_saved_and_audited(): void
    {
        $this->actingAs($this->admin)->put(route('operations.storage.quota'), ['quota_gb' => 2])->assertRedirect();
        $this->assertSame(2 * 1073741824, StorageQuota::query()->value('quota_bytes'));
        $this->actingAs($this->admin)->put(route('operations.storage.quota'), ['quota_gb' => 0])->assertSessionHasErrors('quota_gb');

        $this->actingAs($this->admin)->put(route('operations.storage.retention'), ['days' => ['import_files' => 120, 'scan_photos' => 0]])->assertRedirect();
        $this->assertSame(120, (int) RetentionSetting::query()->where('category', 'import_files')->value('days'));
        $this->actingAs($this->admin)->get(route('operations.storage'))->assertSee('Files nobody owns')->assertSee('120');
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'retention.periods_set')->exists()));
    }

    public function test_the_currency_setting_changes_how_amounts_are_printed_for_that_organisation_only(): void
    {
        [$other] = $this->company('Globex');
        $this->assertSame('R 1 234.50', $this->inOrg(fn () => Cents::format(123450)));

        $this->actingAs($this->admin)->put(route('operations.settings.save'), ['currency_code' => 'usd', 'currency_symbol' => '$'])->assertRedirect();

        $this->assertSame('$ 1 234.50', $this->inOrg(fn () => Cents::format(123450)));
        $this->assertSame('R 1 234.50', $this->inOrg(fn () => Cents::format(123450), $other));
        $this->assertSame('USD', Team::query()->find($this->team->id)->currency_code);
        $this->actingAs($this->admin)->put(route('operations.settings.save'), ['currency_code' => 'US1', 'currency_symbol' => '$'])->assertSessionHasErrors('currency_code');
    }

    public function test_the_notice_rules_are_saved_and_a_default_row_is_never_kept(): void
    {
        // Every row of the form is submitted; an unticked box is simply absent. Only support.assigned has its e-mail switched off.
        $rules = collect(array_keys(NoticeCatalogue::TYPES))->mapWithKeys(fn ($t) => [$t => ['in_app' => '1', 'mail' => '1']])->all();
        unset($rules['support.assigned']['mail']);
        $this->actingAs($this->admin)->put(route('operations.notifications.save'), ['rules' => $rules])->assertRedirect();

        $this->assertSame(['support.assigned'], $this->inOrg(fn () => NotificationRule::query()->pluck('type')->all()), 'a type that differs from the default is kept; the rest are defaults and have no row');
        $this->actingAs($this->admin)->put(route('operations.notifications.save'), ['rules' => $rules])->assertSessionHas('status', 'Nothing changed.');
    }

    public function test_a_person_saves_their_own_choices_and_marks_their_notices_read(): void
    {
        $this->actingAs($this->requester)->put(route('account.notifications.update'), ['prefs' => [
            'transactional' => ['mail' => '0'], 'alerts' => ['mail' => '1', 'in_app' => '1', 'digest' => 'daily', 'quiet_from' => '22:00', 'quiet_until' => '06:00'],
        ]])->assertRedirect();

        $alerts = NotificationPreference::query()->where('user_id', $this->requester->id)->where('category', 'alerts')->firstOrFail();
        $this->assertSame(['daily', '22:00', '06:00', true], [$alerts->digest, $alerts->quiet_from, $alerts->quiet_until, $alerts->mail]);
        $this->assertFalse((bool) NotificationPreference::query()->where('user_id', $this->requester->id)->where('category', 'transactional')->value('mail'));
        $this->actingAs($this->requester)->put(route('account.notifications.update'), ['prefs' => ['alerts' => ['quiet_from' => '25:00']]])->assertSessionHasErrors();
        $this->actingAs($this->requester)->post(route('account.notifications.read'))->assertRedirect();
    }

    public function test_a_backup_and_a_restore_test_are_queued_for_the_people_who_may_and_audited(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)->post(route('operations.backups.take'))->assertRedirect();
        $this->actingAs($this->admin)->post(route('operations.backups.test'), ['file' => 'assets-20261207-021000.sqlite'])->assertRedirect();
        $this->actingAs($this->admin)->post(route('operations.backups.test'), ['file' => '../../etc/passwd'])->assertSessionHasErrors('file');

        Queue::assertPushed(RunBackup::class);
        Queue::assertPushed(RunRestoreTest::class, fn ($j) => $j->file === 'assets-20261207-021000.sqlite');
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'backup.requested')->exists()));
    }

    public function test_a_refusal_is_in_the_security_log_and_the_log_shows_only_this_organisations_events(): void
    {
        [$other] = $this->company('Globex');
        SecurityEvent::query()->create(['organisation_id' => $other->id, 'kind' => 'access_denied', 'detail' => 'globex-secret']);

        $this->actingAs($this->requester)->get(route('operations.index'))->assertForbidden();

        $event = SecurityEvent::query()->where('user_id', $this->requester->id)->firstOrFail();
        $this->assertSame('access_denied', $event->kind);
        $this->assertStringContainsString('operations.index', (string) $event->detail);
        $this->assertNotNull($event->ip_hash);
        $this->assertStringNotContainsString('127.0.0.1', (string) $event->ip_hash);

        $this->actingAs($this->auditor)->get(route('operations.security'))->assertOk()->assertSee('operations.index')->assertDontSee('globex-secret');
    }

    public function test_a_failed_sign_in_from_infodot_is_logged_with_its_reason_only(): void
    {
        Sso::log('error', ['reason' => 'token_invalid', 'email' => 'secret@example.test'], 'warning');

        $event = SecurityEvent::query()->where('kind', 'sign_in_failed')->firstOrFail();
        $this->assertStringContainsString('token_invalid', (string) $event->detail);
        $this->assertStringNotContainsString('secret@example.test', json_encode($event->toArray()));
    }

    public function test_sessions_are_listed_for_this_organisations_people_and_an_administrator_may_end_one(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            ['id' => str_repeat('a', 40), 'user_id' => $this->desk->id, 'ip_address' => '10.0.0.9', 'user_agent' => 'Mozilla/5.0 Chrome/120', 'payload' => '', 'last_activity' => now()->getTimestamp()],
            ['id' => str_repeat('b', 40), 'user_id' => User_none($this), 'ip_address' => '10.0.0.8', 'user_agent' => 'Firefox', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ]);

        $page = $this->actingAs($this->admin)->get(route('operations.security'))->assertOk()->assertSee($this->desk->name)->assertSee('Chrome')->assertDontSee('10.0.0.9');
        $this->assertTrue(app(Sessions::class)->active()->contains(fn ($s) => $s->user_id === $this->desk->id));
        $this->assertFalse(app(Sessions::class)->active()->contains(fn ($s) => $s->id === str_repeat('b', 40)));

        $this->actingAs($this->admin)->post(route('operations.security.end', str_repeat('b', 40)))->assertSessionHasErrors('security');
        $this->assertSame(1, DB::table('sessions')->where('id', str_repeat('b', 40))->count(), 'not one of this organisation\'s people: untouched');

        $this->actingAs($this->admin)->post(route('operations.security.end', str_repeat('a', 40)))->assertSessionHas('status');
        $this->assertSame(0, DB::table('sessions')->where('id', str_repeat('a', 40))->count());
        $this->assertTrue(SecurityEvent::query()->where('kind', 'session_ended')->where('user_id', $this->desk->id)->exists());
        $this->assertNotNull($page);
    }

    public function test_the_maintenance_screens_plan_raise_work_and_finish_it(): void
    {
        $asset = $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager));
        $number = $asset->asset_number;

        $this->actingAs($this->desk)->post(route('maintenance.plans.store'), ['name' => 'Service', 'target' => 'asset', 'asset_number' => $number, 'interval_days' => 30, 'next_due_on' => '2026-12-07'])->assertRedirect();
        $this->assertSame(1, $this->inOrg(fn () => MaintenancePlan::query()->count()));
        $this->actingAs($this->desk)->post(route('maintenance.plans.store'), ['name' => 'Bad', 'target' => 'asset', 'asset_number' => 'NOPE', 'interval_days' => 30])->assertSessionHasErrors('maintenance');

        $this->actingAs($this->desk)->post(route('maintenance.store'), ['asset_number' => $number, 'title' => 'Check the aircon', 'due_on' => '2026-12-09', 'assigned_to' => $this->engineer->id])->assertRedirect();
        $order = $this->inOrg(fn () => WorkOrder::query()->firstOrFail());
        $this->actingAs($this->requester)->get(route('maintenance.show', $order))->assertOk()->assertSee('Check the aircon');
        $this->actingAs($this->requester)->post(route('maintenance.start', $order))->assertForbidden();
        $this->actingAs($this->desk)->post(route('maintenance.start', $order))->assertForbidden();

        $this->actingAs($this->engineer)->post(route('maintenance.start', $order))->assertRedirect();
        $this->actingAs($this->engineer)->post(route('maintenance.complete', $order), ['cost' => 'R 1 250,00', 'completed_on' => '2026-12-07', 'notes' => 'Replaced the filter.'])->assertRedirect();
        $this->assertSame(125000, (int) $this->inOrg(fn () => $order->fresh())->cost_cents);
        $this->actingAs($this->requester)->get(route('maintenance.show', $order))->assertSee('R 1 250.00');
        $this->actingAs($this->engineer)->post(route('maintenance.complete', $order), ['cost' => 'lots'])->assertSessionHasErrors('maintenance');
    }

    public function test_one_organisation_cannot_open_anothers_work_order(): void
    {
        [$other, $owner] = $this->company('Globex');
        $mine = $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager));
        $order = $this->inOrg(fn () => app(Maintenance::class)->raise($this->desk, ['asset_id' => $mine->id, 'title' => 'Ours', 'due_on' => '2026-12-09']));
        $stranger = $this->member($other, Role::SystemAdministrator);

        $this->actingAs($stranger)->get(route('maintenance.show', $order))->assertNotFound();
        $this->assertNotNull(CurrentOrganisation::class);
        $this->assertNotNull($owner);
    }
}

/** A session that belongs to nobody in the organisation (a user with no role here). */
function User_none(TestCase $t): int
{
    return User::factory()->create()->id;
}
