<?php

namespace Tests\Feature\Operations;

use App\Enums\Role;
use App\Mail\ReportDeliveryMail;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\NotificationRule;
use App\Models\ReportSchedule;
use App\Models\SavedReport;
use App\Models\User;
use App\Notifications\AssetsNotification;
use App\Notifications\DigestNotice;
use App\Notifications\SupportNotice;
use App\Services\Notifications\Digest;
use App\Services\Notifications\NoticePolicy;
use App\Services\Register\AssetChanges;
use App\Services\Reports\ReportDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class NotificationEngineTest extends TestCase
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

    private function channels(User $user, string $type, ?CarbonImmutable $now = null): array
    {
        return app(NoticePolicy::class)->channels($user, $type, $this->team->id, $now);
    }

    private function prefer(User $user, string $category, array $values): void
    {
        NotificationPreference::query()->updateOrCreate(['user_id' => $user->id, 'category' => $category], $values);
    }

    public function test_a_needs_you_notice_goes_to_the_app_and_to_mail_and_a_heads_up_only_to_the_app_until_the_person_opts_in(): void
    {
        $this->assertSame(['database', 'mail'], $this->channels($this->desk, 'support.assigned'));
        $this->assertSame(['database'], $this->channels($this->desk, 'support.sla_warning'));

        $this->prefer($this->desk, 'alerts', ['mail' => true, 'in_app' => true]);
        $this->assertSame(['database', 'mail'], $this->channels($this->desk, 'support.sla_warning'));
    }

    public function test_turning_mail_off_never_hides_a_notice_that_needs_the_person(): void
    {
        $this->prefer($this->desk, 'transactional', ['mail' => false, 'in_app' => false]);

        $this->assertSame(['database'], $this->channels($this->desk, 'support.assigned'));
    }

    public function test_the_digest_and_quiet_hours_hold_back_a_heads_up_by_mail_and_the_notice_stays_in_the_app(): void
    {
        $this->prefer($this->desk, 'alerts', ['mail' => true, 'digest' => 'daily']);
        $this->assertSame(['database'], $this->channels($this->desk, 'maintenance.due'));

        // 22:00 to 06:00 in Johannesburg (UTC+2): 23:00 SAST is inside, 12:00 SAST is outside.
        $this->prefer($this->desk, 'alerts', ['mail' => true, 'digest' => 'off', 'quiet_from' => '22:00', 'quiet_until' => '06:00']);
        $this->assertSame(['database'], $this->channels($this->desk, 'maintenance.due', CarbonImmutable::parse('2026-12-07 23:00', 'Africa/Johannesburg')));
        $this->assertSame(['database', 'mail'], $this->channels($this->desk, 'maintenance.due', CarbonImmutable::parse('2026-12-07 12:00', 'Africa/Johannesburg')));
        $this->assertSame(['database'], $this->channels($this->desk, 'maintenance.due', CarbonImmutable::parse('2026-12-08 03:00', 'Africa/Johannesburg')));
    }

    public function test_an_organisation_rule_can_switch_a_channel_off_for_everyone(): void
    {
        $this->inOrg(fn () => NotificationRule::query()->create(['type' => 'support.assigned', 'in_app' => true, 'mail' => false]));

        $this->assertSame(['database'], $this->channels($this->desk, 'support.assigned'));
        $this->assertSame(['database', 'mail'], $this->channels($this->desk, 'support.reply'));
    }

    public function test_an_address_that_cannot_receive_mail_is_never_mailed(): void
    {
        $this->desk->forceFill(['email_verified_at' => null])->save();
        $this->assertSame(['database'], $this->channels($this->desk->fresh(), 'support.assigned'));

        $this->engineer->forceFill(['email' => 'former-user-1@deleted.invalid'])->save();
        $this->assertSame(['database'], $this->channels($this->engineer->fresh(), 'support.assigned'));
    }

    public function test_the_mail_shows_the_words_as_written_and_a_heads_up_carries_the_one_click_unsubscribe(): void
    {
        $notice = new SupportNotice('maintenance.due', 'Maintenance is due', 'Order #06033 for TCG-123.456 (2 items)', 'https://example.test/x');
        $mail = $notice->toMail($this->desk);

        $this->assertStringContainsString('\\#06033', implode(' ', $mail->introLines), 'escaped for the HTML part');
        $text = (string) app(Markdown::class)->renderText('notifications::email', $mail->data());
        $this->assertStringContainsString('Order #06033 for TCG-123.456 (2 items)', $text, 'the plain-text part has no backslashes');
        $this->assertStringContainsString('/notifications/unsubscribe/'.$this->desk->id.'/alerts', implode(' ', $mail->outroLines));
        $this->assertCount(1, $mail->callbacks);

        $transactional = (new SupportNotice('support.assigned', 'A call', 'Yours.', 'https://example.test/x'))->toMail($this->desk);
        $this->assertCount(0, $transactional->callbacks, 'a notice that needs the person has no unsubscribe');
    }

    public function test_the_unsubscribe_link_works_without_signing_in_only_when_signed_and_only_for_that_category(): void
    {
        $this->prefer($this->desk, 'alerts', ['mail' => true]);
        $this->prefer($this->desk, 'transactional', ['mail' => true]);
        $url = AssetsNotification::unsubscribeUrl($this->desk, 'alerts');

        $this->get(preg_replace('/signature=[^&]+/', 'signature=nope', $url))->assertForbidden();
        $this->assertTrue((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->value('mail'));

        $this->post($url)->assertOk()->assertSee('You are unsubscribed');
        $this->assertFalse((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->value('mail'));
        $this->assertTrue((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'transactional')->value('mail'));
    }

    public function test_opening_the_unsubscribe_link_changes_nothing_and_only_the_button_does_and_an_old_link_stops_working(): void
    {
        $this->prefer($this->desk, 'alerts', ['mail' => true]);
        $url = AssetsNotification::unsubscribeUrl($this->desk, 'alerts');

        // A mail scanner or link preview opens the link: it sees a page with a button and nothing is switched off.
        $this->get($url)->assertOk()->assertSee('Nothing changes until you press the button')->assertDontSee('You are unsubscribed');
        $this->assertTrue((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->value('mail'));

        $this->post($url)->assertOk()->assertSee('You are unsubscribed');
        $this->assertFalse((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->value('mail'));

        $this->prefer($this->desk, 'alerts', ['mail' => true]);
        $this->travel(AssetsNotification::UNSUBSCRIBE_DAYS + 1)->days();
        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();
        $this->assertTrue((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->value('mail'));
    }

    public function test_a_person_who_keeps_heads_ups_out_of_the_app_still_gets_the_digest(): void
    {
        $this->prefer($this->desk, 'alerts', ['mail' => true, 'in_app' => false, 'digest' => 'daily']);
        $this->inOrg(fn () => $this->desk->notify(new SupportNotice('maintenance.due', 'Maintenance is due', '2 overdue', 'https://example.test/m')));

        $row = $this->desk->notifications()->firstOrFail();
        $this->assertSame('1', $row->data['mail_pending']);
        $this->assertSame('1', $row->data['hidden'], 'kept for the digest, never shown in the app');
        $this->assertSame(0, AssetsNotification::whereData($this->desk->unreadNotifications(), 'hidden', null)->count());

        Notification::fake();
        $this->assertSame(1, app(Digest::class)->send());
        Notification::assertSentTo($this->desk, DigestNotice::class, fn (DigestNotice $d) => count($d->items) === 1 && $d->items[0]['title'] === 'Maintenance is due');
        $this->assertSame('0', $row->fresh()->data['mail_pending']);
        $this->assertSame(0, app(Digest::class)->send(), 'sent once, however often the command runs');
    }

    public function test_quiet_hours_hold_the_mail_and_release_it_when_they_end_instead_of_dropping_it(): void
    {
        $this->prefer($this->desk, 'alerts', ['mail' => true, 'in_app' => true, 'digest' => 'off', 'quiet_from' => '22:00', 'quiet_until' => '06:00']);

        $this->at('2026-12-07 23:00');
        Mail::fake();
        $this->inOrg(fn () => $this->desk->notify(new SupportNotice('maintenance.due', 'Maintenance is due', '2 overdue', 'https://example.test/m')));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame('1', $this->desk->notifications()->firstOrFail()->data['mail_pending']);

        $this->assertSame(0, app(Digest::class)->releaseQuiet(CarbonImmutable::parse('2026-12-07 23:30', 'Africa/Johannesburg')), 'still quiet');

        Notification::fake();
        $this->assertSame(1, app(Digest::class)->releaseQuiet(CarbonImmutable::parse('2026-12-08 07:00', 'Africa/Johannesburg')));
        Notification::assertSentTo($this->desk, DigestNotice::class, fn (DigestNotice $d) => $d->held && count($d->items) === 1);
        $this->assertSame(0, app(Digest::class)->releaseQuiet(CarbonImmutable::parse('2026-12-08 07:15', 'Africa/Johannesburg')), 'released once');
    }

    public function test_quiet_hours_need_both_ends_and_say_so(): void
    {
        $this->actingAs($this->desk)->from(route('account.notifications'))->put(route('account.notifications.update'), ['prefs' => ['alerts' => ['mail' => '1', 'quiet_from' => '22:00']]])
            ->assertSessionHasErrors(['prefs.alerts.quiet_until']);
        $this->assertNull(NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->value('quiet_from'));
    }

    public function test_a_delivery_is_logged_without_its_text_and_a_failure_raises_one_alert(): void
    {
        Mail::fake();
        config(['assets.alerts.email' => 'ops@example.test']);
        Cache::flush();
        $notice = new SupportNotice('support.assigned', 'A call is yours', 'A secret sentence.', 'https://example.test/x');

        event(new NotificationFailed($this->desk, $notice, 'mail', ['exception' => new RuntimeException('smtp down')]));
        event(new NotificationFailed($this->desk, $notice, 'mail', ['exception' => new RuntimeException('smtp down')]));

        $rows = NotificationDelivery::query()->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['failed', 'RuntimeException', 'support.assigned', 'mail'], [$rows[0]->status, $rows[0]->error, $rows[0]->type, $rows[0]->channel]);
        $this->assertStringNotContainsString('secret', json_encode($rows->toArray()));
        $this->assertTrue(Cache::has('operator-alert.'.sha1('A notice failed to send')), 'one alert is raised, and the hour-long guard holds');
    }

    public function test_a_real_send_records_the_app_and_mail_deliveries(): void
    {
        Mail::fake();
        $this->desk->notify(new SupportNotice('support.assigned', 'A call is yours', 'Please look.', 'https://example.test/x'));

        $this->assertSame(['database', 'mail'], NotificationDelivery::query()->orderBy('id')->pluck('channel')->all());
        $this->assertSame(['sent', 'sent'], NotificationDelivery::query()->pluck('status')->all());
    }

    public function test_the_daily_digest_goes_once_a_day_to_people_who_chose_it_and_never_empty(): void
    {
        Notification::fake();
        $this->prefer($this->desk, 'alerts', ['mail' => true, 'digest' => 'daily']);
        $now = CarbonImmutable::now();

        $this->assertSame(0, app(Digest::class)->send($now), 'nothing to say, nothing sent');

        $this->desk->notifications()->create(['id' => (string) Str::uuid(), 'type' => SupportNotice::class, 'data' => ['type' => 'maintenance.due', 'title' => 'Maintenance is due', 'message' => '2 overdue', 'url' => 'https://example.test/m', 'mail_pending' => '1'], 'created_at' => $now->subHours(2), 'updated_at' => $now->subHours(2)]);
        $this->desk->notifications()->create(['id' => (string) Str::uuid(), 'type' => SupportNotice::class, 'data' => ['type' => 'support.assigned', 'title' => 'A call', 'message' => 'Yours', 'url' => 'https://example.test/c', 'mail_pending' => '1'], 'created_at' => $now->subHours(1), 'updated_at' => $now->subHours(1)]);

        $this->assertSame(1, app(Digest::class)->send($now));
        $this->assertSame(0, app(Digest::class)->send($now), 'once a day, however often the command runs');
        Notification::assertSentToTimes($this->desk, DigestNotice::class, 1);
        Notification::assertSentTo($this->desk, DigestNotice::class, fn (DigestNotice $d) => count($d->items) === 1 && $d->items[0]['title'] === 'Maintenance is due');
    }

    public function test_an_approval_request_tells_the_approvers_but_not_the_person_who_asked(): void
    {
        Notification::fake();
        $manager = $this->member($this->team, Role::AssetManager);
        $this->inOrg(fn () => app(AssetChanges::class)->create($this->admin, ['description' => 'Laptop', 'acquisition_cost_cents' => 100000, 'current_value_cents' => 100000]));

        Notification::assertSentTo($manager, SupportNotice::class, fn (SupportNotice $n) => $n->type === 'approval.requested');
        Notification::assertNotSentTo($this->admin, SupportNotice::class, fn (SupportNotice $n) => $n->type === 'approval.requested');
        Notification::assertNotSentTo($this->requester, SupportNotice::class, fn (SupportNotice $n) => $n->type === 'approval.requested');
    }

    public function test_a_scheduled_report_goes_to_the_person_who_kept_it_only_while_they_may_export_it(): void
    {
        Mail::fake();
        $this->inOrg(function () {
            $saved = SavedReport::query()->create(['user_id' => $this->admin->id, 'name' => 'Everything', 'report_key' => 'assets', 'spec' => ['columns' => ['asset_number', 'description']], 'shared' => true]);
            ReportSchedule::query()->create(['saved_report_id' => $saved->id, 'created_by' => $this->admin->id, 'frequency' => 'daily', 'format' => 'csv', 'active' => true]);

            $this->assertSame(1, app(ReportDelivery::class)->deliverDue(CarbonImmutable::now()));
            Mail::assertSent(ReportDeliveryMail::class, fn ($m) => $m->hasTo($this->admin->email) && count($m->to) === 1 && str_ends_with($m->filename, '.csv'));
            $this->assertSame(0, app(ReportDelivery::class)->deliverDue(CarbonImmutable::now()->addHours(2)), 'not due again within the day');
            $this->assertSame(1, app(ReportDelivery::class)->deliverDue(CarbonImmutable::now()->addDay()), 'due again the next day');

            // The person loses the right to export: nothing is sent and the failure is on record.
            $saved2 = SavedReport::query()->create(['user_id' => $this->requester->id, 'name' => 'Mine', 'report_key' => 'assets', 'spec' => ['columns' => ['asset_number']], 'shared' => false]);
            ReportSchedule::query()->create(['saved_report_id' => $saved2->id, 'created_by' => $this->requester->id, 'frequency' => 'daily', 'format' => 'csv', 'active' => true]);
            $this->assertSame(0, app(ReportDelivery::class)->deliverDue(CarbonImmutable::now()->addDays(3)) - 1, 'only the administrator\'s schedule is sent');
            Mail::assertNotSent(ReportDeliveryMail::class, fn ($m) => $m->hasTo($this->requester->email));
        });

        $this->assertTrue(NotificationDelivery::query()->where('type', 'report.delivered')->where('status', 'failed')->where('error', 'not_allowed')->exists());
    }
}
