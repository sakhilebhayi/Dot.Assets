<?php

use App\Http\Middleware\ApiGate;
use App\Http\Middleware\EnsureOrganisation;
use App\Http\Middleware\RequiresPermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TidyQueryString;
use App\Http\Middleware\TrustedHostList;
use App\Services\Security\SecurityLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['permission' => RequiresPermission::class, 'organisation' => EnsureOrganisation::class, 'api.gate' => ApiGate::class]);

        // Baseline browser protections (enforced headers and a nonce-based CSP) on every response.
        $middleware->append(SecurityHeaders::class);

        // A list or an absurd page number in a query string is dropped before any page reads it, so no page fails on input only a hand-made address can carry.
        $middleware->web(append: [TidyQueryString::class]);

        // Pin the Host header to the production host(s) (config security.trusted_hosts, default the APP_URL host).
        $middleware->trustHosts(at: fn () => TrustedHostList::patterns(), subdomains: false);

        // The browser posts CSP violation reports to /csp-report on its own, without a session or token.
        $middleware->validateCsrfTokens(except: ['csp-report', 'notifications/unsubscribe/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A refused request (the person lacks the permission, or the policy says no) is a line in the security log. The response itself is unchanged: returning null lets
        // the framework render it as it always did.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($e instanceof AuthorizationException || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403)) {
                app(SecurityLog::class)->denied($request);
            }

            return null;
        });

        $exceptions->shouldRenderJsonWhen(
            // The scan station talks to three endpoints with fetch: a refusal there must be JSON the script can read, never a redirect to a page.
            fn (Request $request) => $request->is('api/*', 'verification/sync', 'verification/records/*/photos', 'verification/*/manifest'),
        );
    })->create();
