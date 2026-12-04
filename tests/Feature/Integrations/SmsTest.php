<?php

namespace Tests\Feature\Integrations;

use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\SmsNumber;
use App\Notifications\SupportNotice;
use App\Services\Notifications\NoticePolicy;
use App\Services\Notifications\Sms\FakeSms;
use App\Services\Notifications\Sms\Sms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/** Optional SMS (P11, spec section 32): off until a provider is chosen, a confirmed number, a chosen category, an urgent kind of notice, a title and nothing else. */
class SmsTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        config(['queue.default' => 'sync']);
        FakeSms::reset();
    }

    protected function tearDown(): void
    {
        FakeSms::reset();
        $this->tearDownSupport();
        parent::tearDown();
    }

    private function on(): void
    {
        config(['assets.sms.driver' => 'fake']);
    }

    private function confirmedNumber(): void
    {
        $this->on();
        app(Sms::class)->start($this->desk, '082 123 4567');
        $code = $this->lastCode();
        app(Sms::class)->confirm($this->desk, $code);
        FakeSms::reset();
    }

    private function lastCode(): string
    {
        preg_match('/(\d{6})/', end(FakeSms::$sent)['text'], $m);

        return $m[1];
    }

    private function wantsSms(string $category): void
    {
        NotificationPreference::query()->updateOrCreate(['user_id' => $this->desk->id, 'category' => $category], ['mail' => true, 'in_app' => true, 'sms' => true]);
    }

    public function test_sms_is_off_by_default_and_nobody_can_start_it(): void
    {
        $this->assertFalse(app(Sms::class)->available());

        $this->expectException(ValidationException::class);
        app(Sms::class)->start($this->desk, '0821234567');
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function numbers(): array
    {
        return [
            'local' => ['082 123 4567', '+27821234567'], 'international' => ['+27 82 123 4567', '+27821234567'], 'double zero' => ['0027821234567', '+27821234567'], 'other country' => ['+44 7700 900123', '+447700900123'],
            'too short' => ['12345', null], 'letters' => ['call me', null], 'too long' => ['+1234567890123456789', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_are_normalised_or_refused(string $input, ?string $expected): void
    {
        $this->assertSame($expected, Sms::normalise($input));
    }

    public function test_a_number_is_proved_with_a_code_that_is_stored_hashed_and_expires(): void
    {
        $this->on();
        app(Sms::class)->start($this->desk, '0821234567');

        $this->assertCount(1, FakeSms::$sent);
        $this->assertSame('+27821234567', FakeSms::$sent[0]['to']);
        $code = $this->lastCode();
        $this->assertStringNotContainsString($code, (string) DB::table('sms_numbers')->value('code_hash'));
        $this->assertNull(app(Sms::class)->numberFor($this->desk), 'An unconfirmed number is never used.');

        $this->travel(16)->minutes();
        try {
            app(Sms::class)->confirm($this->desk, $code);
            $this->fail('An expired code must be refused.');
        } catch (ValidationException) {
            $this->assertNull(app(Sms::class)->numberFor($this->desk));
        }
    }

    public function test_a_wrong_code_is_refused_five_times_then_the_number_must_be_started_again(): void
    {
        $this->on();
        app(Sms::class)->start($this->desk, '0821234567');
        $code = $this->lastCode();

        for ($i = 0; $i < 5; $i++) {
            try {
                app(Sms::class)->confirm($this->desk, '000000');
            } catch (ValidationException) {
                // expected
            }
        }

        $this->expectException(ValidationException::class);
        app(Sms::class)->confirm($this->desk, $code);
    }

    public function test_the_right_code_confirms_and_a_new_code_cannot_be_asked_for_within_a_minute(): void
    {
        $this->on();
        app(Sms::class)->start($this->desk, '0821234567');

        try {
            app(Sms::class)->start($this->desk, '0821234567');
            $this->fail('A second code within a minute must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('number', $e->errors());
        }

        app(Sms::class)->confirm($this->desk, $this->lastCode());
        $this->assertSame('+27821234567', app(Sms::class)->numberFor($this->desk));

        app(Sms::class)->remove($this->desk);
        $this->assertNull(app(Sms::class)->numberFor($this->desk));
    }

    public function test_a_provider_that_fails_gives_a_message_and_stores_nothing(): void
    {
        $this->on();
        FakeSms::$fail = true;

        try {
            app(Sms::class)->start($this->desk, '0821234567');
            $this->fail('Expected a refusal');
        } catch (ValidationException) {
            $this->assertSame(0, SmsNumber::query()->count());
        }
    }

    public function test_sms_is_a_channel_only_for_an_urgent_kind_of_notice_a_confirmed_number_and_a_choice(): void
    {
        $this->confirmedNumber();
        $channels = fn (string $type) => app(NoticePolicy::class)->channels($this->desk, $type, $this->team->id);

        $this->assertNotContains('sms', $channels('support.sla_breach'), 'Nobody is texted until they choose it.');

        $this->wantsSms('transactional');
        $this->assertContains('sms', $channels('support.sla_breach'));
        $this->assertContains('sms', $channels('incident.declared'));
        $this->assertNotContains('sms', $channels('support.assigned'), 'Only the short urgent list may be texted.');
        $this->assertNotContains('sms', $channels('automation.report'));

        config(['assets.sms.driver' => 'none']);
        $this->assertNotContains('sms', $channels('support.sla_breach'), 'With no provider there is no SMS channel at all.');
    }

    public function test_a_person_who_has_not_confirmed_a_number_is_never_texted(): void
    {
        $this->on();
        $this->wantsSms('transactional');
        $this->assertNotContains('sms', app(NoticePolicy::class)->channels($this->desk, 'support.sla_breach', $this->team->id));

        app(Sms::class)->start($this->desk, '0821234567');
        $this->assertNotContains('sms', app(NoticePolicy::class)->channels($this->desk, 'support.sla_breach', $this->team->id));
    }

    public function test_the_text_is_the_title_only_short_and_without_a_link_and_the_delivery_is_logged(): void
    {
        $this->confirmedNumber();
        $this->wantsSms('transactional');

        $this->inOrg(fn () => $this->desk->notify(new SupportNotice('support.sla_breach', 'Call SUP-000012 has missed its target', 'Customer Jane Doe at Acme is waiting. R45 000 laptop.', url('/support/12'))));

        $this->assertCount(1, FakeSms::$sent);
        $text = FakeSms::$sent[0]['text'];
        $this->assertSame('+27821234567', FakeSms::$sent[0]['to']);
        $this->assertStringStartsWith('Dot.Assets: ', $text);
        $this->assertLessThanOrEqual(160, mb_strlen($text));
        $this->assertStringNotContainsString('Jane', $text);
        $this->assertStringNotContainsString('http', $text);
        $this->assertTrue(NotificationDelivery::query()->where('channel', 'sms')->where('status', 'sent')->where('type', 'support.sla_breach')->exists());
    }

    public function test_a_provider_failure_is_logged_as_a_failed_delivery_and_never_loses_the_in_app_notice(): void
    {
        $this->confirmedNumber();
        $this->wantsSms('transactional');
        FakeSms::$fail = true;
        Log::spy();

        try {
            $this->inOrg(fn () => $this->desk->notify(new SupportNotice('support.sla_breach', 'A breach', 'Words.', url('/support/12'))));
        } catch (\Throwable) {
            // The failure may surface; what matters is the record below.
        }

        $this->assertSame(1, $this->desk->notifications()->count(), 'The in-app notice is there whatever the text did.');
        $this->assertTrue(NotificationDelivery::query()->where('channel', 'sms')->where('status', 'failed')->exists());
    }

    public function test_the_notices_page_shows_the_sms_section_only_when_a_provider_exists_and_saves_a_confirmed_choice(): void
    {
        $this->actingAs($this->desk)->get('/account/notifications')->assertOk()->assertSee('Text messages are not switched on');

        $this->on();
        $this->actingAs($this->desk)->get('/account/notifications')->assertOk()->assertSee('Send me a code')->assertDontSee('Text me the urgent ones');

        $this->actingAs($this->desk)->post('/account/sms', ['number' => '0821234567'])->assertRedirect();
        $this->actingAs($this->desk)->post('/account/sms/confirm', ['code' => '111111'])->assertSessionHasErrors('code');
        $this->actingAs($this->desk)->post('/account/sms/confirm', ['code' => $this->lastCode()])->assertRedirect();

        $this->actingAs($this->desk)->get('/account/notifications')->assertOk()->assertSee('Text me the urgent ones');
        $this->actingAs($this->desk)->put('/account/notifications', ['prefs' => ['transactional' => ['mail' => '1', 'sms' => '1'], 'alerts' => ['mail' => '0']]])->assertRedirect();
        $this->assertTrue((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'transactional')->value('sms'));

        $this->actingAs($this->desk)->delete('/account/sms')->assertRedirect();
        $this->assertFalse((bool) NotificationPreference::query()->where('user_id', $this->desk->id)->where('category', 'transactional')->value('sms'));
    }
}
