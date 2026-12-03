<?php

/*
 * Opens every page as the right signed-in person, in-process, against the application exactly as production boots it:
 * routes, config and events must ALL be cached or this refuses to run. Drive it with tests/Support/signed-in-smoke.sh,
 * which builds a throwaway SQLite database, caches, runs this, and cleans up.
 *
 *   php tests/Support/signed-in-smoke.php
 *
 * Exit code 0 when every page answers what it should, host pinning holds and a real InfoDot hand-off signs a person in.
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Tests\Support\SignedInSmoke;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

foreach (['routes' => $app->routesAreCached(), 'config' => $app->configurationIsCached(), 'events' => $app->eventsAreCached()] as $what => $cached) {
    if (! $cached) {
        fwrite(STDERR, "REFUSING TO RUN: {$what} are not cached. Use tests/Support/signed-in-smoke.sh.\n");
        exit(2);
    }
}

Artisan::call('migrate', ['--force' => true]);
$host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

$smoke = new SignedInSmoke;
$people = $smoke->seed();
$kernel = $app->make(HttpKernel::class);

$failures = 0;
printf("%-9s %-46s %s\n", 'AS', 'GET', 'STATUS');

foreach ($smoke->pages() as $page) {
    // A new browser per page: no session left over from the previous person (the array driver lives in this process).
    $app['session.store']->flush();
    Auth::forgetGuards();
    Auth::shouldUse('web');

    if ($page['who'] !== 'guest') {
        Auth::guard('web')->setUser($people[$page['who']]);
    }

    $request = Request::create('https://'.$host.$page['uri'], 'GET');
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $kernel->terminate($request, $response);

    $expected = $page['expect'] ?? 200;
    $ok = $status === $expected;
    $failures += $ok ? 0 : 1;
    printf("%-9s %-46s %d%s\n", $page['who'], $page['uri'], $status, $ok ? '' : "   <-- FAIL (expected {$expected})");
}

// Host pinning (TrustHosts): an unknown Host is refused, a health probe is not.
foreach ([['https://evil.smoke.test/login', 400], ['https://evil.smoke.test/up', 200]] as [$url, $expected]) {
    $app['session.store']->flush();
    Auth::forgetGuards();
    $request = Request::create($url, 'GET');
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $kernel->terminate($request, $response);
    $ok = $status === $expected;
    $failures += $ok ? 0 : 1;
    printf("%-9s %-46s %d%s\n", 'anyone', $url, $status, $ok ? "  (expected {$expected})" : "   <-- FAIL (expected {$expected})");
}

// A real sign-in, not a user planted in the guard: InfoDot's launch page posts a handoff token, the app starts a session and sets a cookie, and the NEXT
// request (with only that cookie) must be authenticated. A stateful-domain or cookie setting only shows once config is cached and APP_URL is the production host.
$token = $people['member']->createToken('smoke-handoff', ['ecosystem:read'])->plainTextToken;
$app['session.store']->flush();
Auth::forgetGuards();
Auth::shouldUse('web');
$post = Request::create('https://'.$host.'/auth/ecosystem', 'POST', ['token' => $token, 'redirect' => '/dashboard'], [], [], ['HTTP_ORIGIN' => 'https://infodot.co.za']);
$response = $kernel->handle($post);
$kernel->terminate($post, $response);
$cookies = [];
foreach ($response->headers->getCookies() as $cookie) {
    $cookies[$cookie->getName()] = $cookie->getValue();
}
$ok = $response->getStatusCode() === 302 && $cookies !== [];
$failures += $ok ? 0 : 1;
printf("%-9s %-46s %d%s\n", 'handoff', 'POST /auth/ecosystem', $response->getStatusCode(), $ok ? '  (session cookie set)' : '   <-- FAIL (expected 302 and a cookie)');

$smoke->forget();

$left = (new SignedInSmoke)->uncoveredRoutes();
if ($left !== []) {
    $failures++;
    fwrite(STDERR, 'Authenticated routes nobody opens: '.implode(', ', $left)."\n");
}

echo $failures === 0 ? "\nOK: every page answered what it should.\n" : "\n{$failures} FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
