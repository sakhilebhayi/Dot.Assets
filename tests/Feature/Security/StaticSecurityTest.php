<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P12: guard rails that read the code, so a pattern the security review ruled out cannot come back unnoticed. Each allowlist entry is a decision
 * with a reason; adding one means a reviewer sees it.
 */
class StaticSecurityTest extends TestCase
{
    /** @return list<string> relative paths under $dir with the given suffix */
    private function files(string $dir, string $suffix): array
    {
        $out = [];

        foreach ((new Finder)->files()->in(base_path($dir))->name('*'.$suffix) as $file) {
            $out[] = str_replace(base_path().'/', '', $file->getPathname());
        }

        sort($out);

        return $out;
    }

    public function test_application_code_never_runs_a_shell_or_evaluates_text(): void
    {
        $found = [];

        foreach ($this->files('app', '.php') as $path) {
            $code = (string) file_get_contents(base_path($path));

            if (preg_match('/(?<![\w>:$])(eval|shell_exec|exec|system|passthru|proc_open|popen|unserialize)\s*\(/', $code, $m)) {
                $found[] = $path.' ('.$m[1].')';
            }
        }

        $this->assertSame([], $found, 'Nothing in app/ may run a command or unserialize text.');
    }

    public function test_raw_sql_statements_are_only_where_they_are_meant_to_be(): void
    {
        $allowed = ['app/Services/Operations/Backups.php' => 'VACUUM INTO with a quoted path, no user input'];
        $found = [];

        foreach ($this->files('app', '.php') as $path) {
            if (preg_match('/DB::(unprepared|statement)\s*\(/', (string) file_get_contents(base_path($path))) && ! array_key_exists($path, $allowed)) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found);
    }

    public function test_unescaped_blade_output_is_only_in_the_places_that_were_reviewed(): void
    {
        // Each of these prints markup the application itself made (repository markdown, a QR code, mail components), never text from a person.
        $allowed = [
            'resources/views/cookies.blade.php', 'resources/views/policy.blade.php', 'resources/views/terms.blade.php', 'resources/views/components/error-layout.blade.php',
            'resources/views/components/checkbox.blade.php', 'resources/views/components/input.blade.php', 'resources/views/profile/two-factor-authentication-form.blade.php', 'resources/views/components/ds/icon.blade.php', // App\Support\Icons::markup: a fixed library of drawn paths
            'resources/views/governance/reviews/show.blade.php', // {!! nl2br(e(...)) !!}: escaped first
        ];
        $found = [];

        foreach ($this->files('resources/views', '.blade.php') as $path) {
            if (str_starts_with($path, 'resources/views/vendor/mail/')) {
                continue; // the mail components are the framework's own, with the text layout's strip_tags
            }

            if (preg_match('/\{!!(?!\s*\$attributes)/', (string) file_get_contents(base_path($path))) && ! in_array($path, $allowed, true)) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found, 'A view prints unescaped output that nobody reviewed.');
    }

    public function test_every_state_changing_route_is_inside_csrf_protection_or_signed_or_a_named_exception(): void
    {
        $exceptions = [
            'csp-report' => 'the browser posts these itself, no session; throttled; stores nothing but the violated directive',
            'notifications/unsubscribe/{user}/{category}' => 'a signed link in an e-mail, throttled (RFC 8058 one-click)',
            'sso/backchannel-logout' => 'InfoDot server to server, verified by its signed logout token, throttled',
            // R-81: the shared dot-connect package's one writing route. No session and no cookie, so there is nothing for CSRF to protect.
            'api/connect/v1/events' => 'InfoDot server to server, every request carries a pass InfoDot signed (dotconnect.pass:events.deliver), throttled; 404 while DOTCONNECT_ENABLED is off',
        ];
        $unprotected = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $methods = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS', 'QUERY']);

            if ($methods === [] || array_key_exists($route->uri(), $exceptions)) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $web = in_array('web', $middleware, true);
            $api = in_array('api', $middleware, true) && count(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'api.gate:'))) === 1;

            if (! $web && ! $api) {
                $unprotected[] = implode('|', $methods).' '.$route->uri();
            }
        }

        $this->assertSame([], $unprotected);
    }

    public function test_the_only_routes_that_skip_the_csrf_check_are_the_two_named_ones(): void
    {
        $this->assertSame(['csp-report', 'notifications/unsubscribe/*'], (function (): array {
            preg_match("/validateCsrfTokens\(except: \[(.*?)\]\)/", (string) file_get_contents(base_path('bootstrap/app.php')), $m);

            return array_map(fn ($s) => trim($s, " '"), explode(',', $m[1]));
        })());
    }

    /** EA review F7: the third way a route can skip CSRF (taking the middleware off the route itself) is pinned too, so it cannot grow unnoticed. */
    public function test_the_only_routes_that_take_the_csrf_middleware_off_themselves_are_the_ecosystem_hand_off_and_the_csp_report(): void
    {
        $skipping = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $excluded = array_filter($route->excludedMiddleware(), fn ($m) => is_string($m) && (str_contains($m, 'VerifyCsrfToken') || str_contains($m, 'ValidateCsrfToken') || str_contains($m, 'PreventRequestForgery')));

            if ($excluded !== []) {
                $skipping[] = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
            }
        }

        sort($skipping);
        $this->assertSame(['POST auth/ecosystem', 'POST csp-report'], $skipping, 'POST /auth/ecosystem is checked by an exact same-origin test (Sec-Fetch-Site / Origin) in EcosystemAuthController instead');
    }
}
