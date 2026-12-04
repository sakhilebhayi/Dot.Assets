<?php

namespace Tests\Feature\Operations;

use App\Mail\ReportDeliveryMail;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use App\Notifications\AssetsNotification;
use App\Notifications\DigestNotice;
use App\Notifications\SupportNotice;
use App\Services\Notifications\NoticeCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/**
 * EA round 2 (mail): every kind of mail the platform sends is rendered, HTML and plain text, and checked for the brand (no Emall wording or palette),
 * for images that exist, for a clickable unsubscribe link in the HTML, and for no raw Markdown link syntax in the plain text.
 */
class MailBrandTest extends TestCase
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

    /** @return array{0: string, 1: string} the HTML and the plain text of one built message */
    private function render(MailMessage $mail): array
    {
        return [(string) $mail->render(), (string) app(Markdown::class)->renderText($mail->markdown, $mail->data())];
    }

    /** @return array<string, AssetsNotification> */
    private function notices(): array
    {
        $notices = [];

        foreach (array_keys(NoticeCatalogue::TYPES) as $type) {
            $notices[$type] = new SupportNotice($type, 'Something to look at', 'A short sentence about it [with brackets] and (a bracket).', 'https://assets.infodot.co.za/dashboard');
        }

        $item = [['title' => 'One', 'message' => 'Two', 'url' => 'https://assets.infodot.co.za/dashboard']];
        $notices['digest'] = new DigestNotice($item);
        $notices['digest (held)'] = new DigestNotice($item, true);

        return $notices;
    }

    public function test_every_mail_is_branded_linked_and_free_of_markdown_in_its_plain_text(): void
    {
        foreach ($this->notices() as $name => $notice) {
            $this->assertMailIsRight($name, $notice);
        }
    }

    private function assertMailIsRight(string $name, AssetsNotification $notice): void
    {
        /** @var User $person */
        $person = $this->desk;
        $mail = $notice->toMail($person);
        [$html, $text] = $this->render($mail);

        foreach (['Emall', 'emall', 'marketplace', 'Multi-vendor', 'Shelf Edge', '#4b58a8', '#1b1e36'] as $leftover) {
            $this->assertStringNotContainsString($leftover, $html, "{$name}: the HTML mail still carries '{$leftover}'");
            $this->assertStringNotContainsString($leftover, $text, "{$name}: the plain-text mail still carries '{$leftover}'");
        }

        $this->assertStringContainsString('Dot.Assets', $html);
        $this->assertStringContainsString('#8a5c07', $html, "{$name}: the amber of the Dot.Assets brand is in the mail");

        // Every image the mail points to is a real file we ship.
        preg_match_all('/<img[^>]+src="([^"]+)"/i', $html, $images);

        foreach ($images[1] as $src) {
            $this->assertFileExists(public_path(ltrim((string) parse_url($src, PHP_URL_PATH), '/')), "{$name}: the mail shows {$src}, which does not exist");
        }

        $this->assertMatchesRegularExpression('/<a [^>]*href="https:\/\/assets\.infodot\.co\.za\/dashboard"/', $html, "{$name}: the opening link is there");

        if (str_contains(strtolower($text), 'one click')) {
            $this->assertMatchesRegularExpression('/<a [^>]*href="[^"]*unsubscribe[^"]*"[^>]*>[^<]*one click/i', $html, "{$name}: the unsubscribe line is a real link");
        }

        $this->assertDoesNotMatchRegularExpression('/\[[^\]]*\]\(https?:/', $text, "{$name}: the plain text shows addresses, not Markdown link syntax");
        $this->assertDoesNotMatchRegularExpression('/^\s*#{1,6}\s/m', $text, "{$name}: the plain text has no Markdown heading mark");
    }

    public function test_the_report_delivery_and_sign_in_code_mails_are_branded_too_and_plain_text_has_no_heading_marks(): void
    {
        $report = new ReportDeliveryMail('Asset register [draft]', 3, __FILE__, 'assets.csv', 'text/csv');
        $code = new SsoClaimCodeMail('Pat *Admin*', '123456', 15);

        foreach (['report delivery' => [$report, 'emails.report-delivery', ['reportName' => 'Asset register [draft]', 'rows' => 3]], 'sign-in code' => [$code, 'emails.sso-claim-code', ['name' => 'Pat *Admin*', 'code' => '123456', 'minutes' => 15]]] as $name => [$mailable, $view, $data]) {
            $html = $mailable->render();
            $text = (string) app(Markdown::class)->renderText($view, $data);

            $this->assertStringContainsString('#8a5c07', $html, "{$name}: the amber of the Dot.Assets brand is in the mail");

            foreach (['Emall', 'marketplace', '#4b58a8'] as $leftover) {
                $this->assertStringNotContainsString($leftover, $html);
                $this->assertStringNotContainsString($leftover, $text);
            }

            $this->assertDoesNotMatchRegularExpression('/^\s*#{1,6}\s/m', $text, "{$name}: no Markdown heading mark in the plain text");
            $this->assertStringNotContainsString('<', $text, "{$name}: no HTML in the plain text");
        }

        $this->assertStringContainsString('123456', (string) app(Markdown::class)->renderText('emails.sso-claim-code', ['name' => 'Pat', 'code' => '123456', 'minutes' => 15]));
    }

    public function test_a_heads_up_mail_has_a_clickable_unsubscribe_and_a_transactional_one_has_none(): void
    {
        $alert = (new SupportNotice('support.sla_warning', 'Close to its target', 'A call is close.', 'https://assets.infodot.co.za/support'))->toMail($this->desk);
        $needsYou = (new SupportNotice('support.assigned', 'Assigned to you', 'A call is yours.', 'https://assets.infodot.co.za/support'))->toMail($this->desk);

        [$alertHtml, $alertText] = $this->render($alert);
        [$needHtml] = $this->render($needsYou);

        $this->assertMatchesRegularExpression('/<a [^>]*href="[^"]*notifications[^"]*unsubscribe[^"]*"|<a [^>]*href="[^"]*unsubscribe[^"]*"/', $alertHtml);
        $this->assertStringContainsString('Stop them with one click: http', $alertText);
        $this->assertStringNotContainsString('Stop them with one click', $needHtml);
    }
}
