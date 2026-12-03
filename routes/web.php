<?php

use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\Auth\SignInEntryController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NotFoundController;
use App\Http\Controllers\ReadyController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\User;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Jetstream\Jetstream;

// Health for the deploy smoke test and uptime monitors: /up is "alive and the database answers", /ready adds "migrated".
Route::get('/up', HealthController::class)->name('health');
Route::get('/ready', ReadyController::class)->name('ready');

Route::get('/', HomeController::class)->name('home');

// The InfoDot hand-off receiver (the fallback to the shared sign-in package), and the entry that keeps the page a person was on.
Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->middleware('throttle:10,1')->name('ecosystem.auth');
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);
Route::get('/sign-in', SignInEntryController::class)->middleware('throttle:60,1,sign-in-entry')->name('sign-in');

// Content-Security-Policy violation reports. The browser posts these by itself, so there is no session, no cookie, no CSRF token and no user.
Route::post('/csp-report', CspReportController::class)
    ->middleware('throttle:60,1,csp-report')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('csp.report');

// Jetstream's termsAndPrivacyPolicy feature covers terms.show and policy.show; a cookie policy has no Jetstream equivalent, so it is wired by hand with the same Markdown source.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
});

// Local-only sign-in for design and audit sessions (the accessibility sweep uses it). Registered only in the 'local' and 'testing' environments, so it does not exist in production:
// the route is absent, not guarded; and only when ASSETS_DEV_ROUTES=true as well (config app.dev_routes, default false), a second switch.
if (app()->environment('local', 'testing') && config('app.dev_routes')) {
    Route::get('/dev/login/{user}', function (Request $request, string $user) {
        $account = User::query()
            ->when(ctype_digit($user), fn ($q) => $q->where('id', (int) $user), fn ($q) => $q->where('email', $user))
            ->firstOrFail();

        // Switching person: drop the previous person's session data first, or Jetstream's session guard sees a different password hash and signs the new person out again.
        $request->session()->flush();
        auth()->login($account);
        $request->session()->regenerate();

        $to = (string) $request->query('to', '/dashboard');

        return redirect(str_starts_with($to, '/') && ! str_starts_with($to, '//') ? $to : '/dashboard');
    })->name('dev.login');
}

// Every address no route answers lands here and gets a 404 (or a 405 when another method would have been answered), inside the web group so the page can read the session.
Route::fallback(NotFoundController::class);
