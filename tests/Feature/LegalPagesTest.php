<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The privacy policy, terms and cookie policy describe Dot.Assets itself. They were copied from Dot.Emall at the start (sellers, carts, orders, Paystack, a
 * dot-emall-session cookie), which Dot.Assets has none of; this keeps that wording from coming back and keeps the cookie table true to the cookie set.
 */
class LegalPagesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function pages(): array
    {
        return [
            'privacy' => ['/privacy-policy', 'responsible party'],
            'terms' => ['/terms-of-service', 'What Dot.Assets is'],
            'cookies' => ['/cookies', 'Cookies we set'],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_legal_page_opens_and_is_about_dot_assets(string $url, string $expected): void
    {
        $response = $this->get($url)->assertOk()->assertSee($expected);

        foreach (['Emall', 'emall', 'marketplace', 'seller', 'Seller', 'cart', 'Paystack', 'buyer', '/contact', '](/policy)', '](/terms)'] as $leftover) {
            $response->assertDontSee($leftover, false);
        }
    }

    /** Production sets no SESSION_COOKIE, so the cookie is named from APP_NAME (config/session.php), which .env.example gives as Dot.Assets. */
    public function test_the_cookie_table_names_the_session_cookie_production_sets(): void
    {
        $this->assertStringContainsString('APP_NAME="Dot.Assets"', (string) file_get_contents(base_path('.env.example')));

        $this->get('/cookies')->assertOk()->assertSee(Str::slug('Dot.Assets').'-session')->assertSee('XSRF-TOKEN');
    }
}
