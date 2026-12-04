<?php

namespace Tests\Feature\Operations;

use App\Models\NotificationPreference;
use App\Notifications\AssetsNotification;
use App\Notifications\DigestNotice;
use App\Notifications\SupportNotice;
use App\Services\Notifications\Digest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/**
 * EA round 4 (mail): the company is named, the plain text has no stray full stop after a signed address and does not say the button's address twice, every needed mail
 * says where to choose what you get, and held notices are never stranded when a person changes their choices.
 */
class RemediationRoundFourMailTest extends TestCase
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

    /** @return array{0: string, 1: string, 2: string} subject, HTML, plain text */
    private function render(SupportNotice $notice): array
    {
        $mail = $notice->toMail($this->desk);

        return [$mail->subject, (string) $mail->render(), (string) app(Markdown::class)->renderText($mail->markdown, $mail->data())];
    }

    public function test_the_mail_names_the_company_in_the_subject_and_the_first_line(): void
    {
        $notice = $this->inOrg(fn () => new SupportNotice('support.assigned', 'Assigned to you', 'A call is yours.', 'https://assets.infodot.co.za/support'));
        [$subject, $html, $text] = $this->render($notice);
        $name = (string) $this->team->name;

        $this->assertNotSame('', $name);
        $this->assertStringContainsString($name, $subject);
        $this->assertStringContainsString('Company: '.$name, $text);
        $this->assertStringContainsString($name, $html);
    }

    public function test_the_plain_text_has_no_full_stop_after_the_signed_address_and_no_repeated_button_address(): void
    {
        $notice = $this->inOrg(fn () => new SupportNotice('support.sla_warning', 'Close to its target', 'A call is close.', 'https://assets.infodot.co.za/support?a=1'));
        [, , $text] = $this->render($notice);

        $this->assertMatchesRegularExpression('/Stop them with one click: https?:\/\/\S+signature=[0-9a-f]+\s*$/m', $text, 'the signed address ends the line');
        $this->assertSame(1, substr_count($text, 'https://assets.infodot.co.za/support?a=1'), 'the button address is said once');
    }

    public function test_a_mail_a_person_needs_says_where_to_choose_what_they_get(): void
    {
        $notice = $this->inOrg(fn () => new SupportNotice('support.assigned', 'Assigned to you', 'A call is yours.', 'https://assets.infodot.co.za/support'));
        [, $html, $text] = $this->render($notice);

        $this->assertStringContainsString(route('account.notifications'), $text);
        $this->assertMatchesRegularExpression('/<a [^>]*href="[^"]*account\/notifications"[^>]*>[^<]*Choose which e-mails you get/', $html);
    }

    public function test_a_digest_lists_the_items_under_the_company_they_belong_to(): void
    {
        $digest = new DigestNotice([
            ['title' => 'One', 'message' => 'a', 'url' => 'https://x.test/1', 'company' => 'Acme Ltd'],
            ['title' => 'Two', 'message' => 'b', 'url' => 'https://x.test/2', 'company' => 'Other Co'],
        ]);
        $text = (string) app(Markdown::class)->renderText($digest->toMail($this->desk)->markdown, $digest->toMail($this->desk)->data());

        $this->assertStringContainsString('Acme Ltd:', $text);
        $this->assertStringContainsString('Other Co:', $text);
        $this->assertLessThan(strpos($text, 'Two'), strpos($text, 'Other Co'));
        $this->assertSame('Your Dot.Assets digest: 2 heads-ups', $digest->toMail($this->desk)->subject, 'two companies: no single name in the subject');
    }

    public function test_held_notices_are_released_when_the_person_clears_their_quiet_hours_or_switches_the_digest_off(): void
    {
        NotificationPreference::query()->updateOrCreate(['user_id' => $this->desk->id, 'category' => 'alerts'], ['mail' => true, 'in_app' => true, 'digest' => 'daily']);
        $this->inOrg(fn () => $this->desk->notify(new SupportNotice('maintenance.due', 'Maintenance is due', '2 overdue', 'https://example.test/m')));
        $this->assertSame('1', $this->desk->notifications()->firstOrFail()->data['mail_pending']);

        $now = CarbonImmutable::parse('2026-12-08 12:00', 'Africa/Johannesburg');
        Notification::fake();
        $this->assertSame(0, app(Digest::class)->releaseQuiet($now), 'still waiting for the daily digest');

        // The person switches the digest off and has no quiet hours: nothing holds the notice any more, so it goes out instead of waiting for ever.
        NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->update(['digest' => 'off', 'quiet_from' => null, 'quiet_until' => null]);
        $this->assertSame(1, app(Digest::class)->releaseQuiet($now));
        Notification::assertSentTo($this->desk, DigestNotice::class, fn (DigestNotice $d) => $d->held && count($d->items) === 1 && ($d->items[0]['company'] ?? '') === $this->team->name);
        $this->assertSame('0', $this->desk->notifications()->firstOrFail()->data['mail_pending']);
    }

    public function test_a_hold_is_lifted_without_a_mail_when_the_person_switched_heads_up_mail_off(): void
    {
        NotificationPreference::query()->updateOrCreate(['user_id' => $this->desk->id, 'category' => 'alerts'], ['mail' => true, 'in_app' => true, 'digest' => 'daily']);
        $this->inOrg(fn () => $this->desk->notify(new SupportNotice('maintenance.due', 'Maintenance is due', '2 overdue', 'https://example.test/m')));
        NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'alerts')->update(['mail' => false]);

        Notification::fake();
        $this->assertSame(0, app(Digest::class)->releaseQuiet(CarbonImmutable::parse('2026-12-08 12:00', 'Africa/Johannesburg')));
        Notification::assertNothingSent();
        $this->assertSame('0', $this->desk->notifications()->firstOrFail()->data['mail_pending']);
        $this->assertNotNull(AssetsNotification::class);
    }
}
