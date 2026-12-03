<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\TestCase;

/** EA-1 O-05: a machine-readable security contact (RFC 9116) and a disclosure policy in the repository. */
class SecurityTxtTest extends TestCase
{
    public function test_security_txt_is_in_the_docroot_with_the_required_fields_and_a_future_expiry(): void
    {
        $path = public_path('.well-known/security.txt');
        $this->assertFileExists($path);

        $fields = [];
        foreach (preg_split('/\R/', trim((string) file_get_contents($path))) as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $fields[$name] = $value;
        }

        $this->assertSame('mailto:security@infodot.co.za', $fields['Contact'] ?? null);
        $this->assertSame('https://infodot.co.za/security', $fields['Policy'] ?? null);
        $this->assertSame('en', $fields['Preferred-Languages'] ?? null);
        $this->assertSame('https://assets.infodot.co.za/.well-known/security.txt', $fields['Canonical'] ?? null);
        $this->assertTrue(Carbon::parse($fields['Expires'] ?? 'yesterday')->isFuture(), 'renew Expires in public/.well-known/security.txt');
        $this->assertTrue(Carbon::parse($fields['Expires'])->lte(now()->addYear()->addDay()), 'RFC 9116: Expires at most a year out');
    }

    public function test_the_deploy_copies_only_the_file_into_the_docroot_and_checks_it(): void
    {
        $deploy = (string) file_get_contents(base_path('.github/workflows/deploy.yml'));

        $this->assertStringContainsString('cp public/.well-known/security.txt "$WELLKNOWN/security.txt"', $deploy);
        $this->assertStringNotContainsString('rsync -a --delete public/.well-known', $deploy, 'never mirror over the host\'s own .well-known files');
        $this->assertStringContainsString('$SITE_URL/.well-known/security.txt', $deploy);
    }

    public function test_the_repository_has_a_disclosure_policy(): void
    {
        $policy = (string) file_get_contents(base_path('SECURITY.md'));

        $this->assertStringContainsString('security@infodot.co.za', $policy);
        $this->assertStringContainsString('Do not open a public GitHub issue', $policy);
    }
}
