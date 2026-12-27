<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the request has the browser session, carries no bearer token, someone
 * is signed in with that session and their account is linked to InfoDot.
 *
 * It sits where EnsureCompanyEntitled sits, one place ahead of it each time: on the signed-in route group
 * (routes/web.php), on Jetstream's own pages (config/jetstream.php) and among Livewire's persistent middleware
 * (AppServiceProvider), so a component update from one of those pages follows too. The company check, and after it
 * `organisation` and `permission:` (which read CurrentOrganisation), therefore always read a company the person still
 * has. It is deliberately NOT in the web group: the home page, sign-in, the hand-off receiver, the signed unsubscribe
 * link, the CSP report, the health checks and the 404 page are in that group, and the REST API (bearer tokens only,
 * ApiGate) and Dot Connect's own routes are outside it. None of them reaches this class: nobody is looked up, nothing
 * is read from the cache, InfoDot is not asked and nothing is written. Dot.Assets has no page that is used without
 * signing in to scan or check an asset: the scan station, a movement's scan and the signed links to a document or a
 * photo are all inside the signed-in group, behind `organisation` and a permission. The two public pages Jetstream's
 * group does hold (terms and privacy policy) are passed straight through before anyone is looked up.
 *
 * Passed through as well (MACHINE_PATHS): the two progress polls (an import and a reconciliation run, every two
 * seconds while a worker is busy) and the two addresses that serve a photo (many on one page). They must never wait
 * on InfoDot. Nothing is missed by that: each still passes `organisation`, its permission and its policy, which
 * answer from the membership in the database, and a lost membership is applied by InfoDot's event and by the person's
 * next ordinary request. The scan station's own requests (the manifest, the sync of scans, a photo upload) are NOT
 * passed through: they write to the register, and a verifier can work at a station for hours without opening any
 * other page.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Assets is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** Public pages inside Jetstream's route group: anyone may read them, so nobody is looked up for them. */
    public const PUBLIC_PAGES = ['terms.show', 'policy.show'];

    /** Addresses a page calls by itself, again and again: the progress polls and the photo addresses. */
    public const MACHINE_PATHS = ['imports.status', 'reconciliation.runs.status', 'verification.photos.show', 'conditions.photos.show'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private readonly FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->hasSession() || filled($request->bearerToken())
            || $request->routeIs(...self::PUBLIC_PAGES, ...self::MACHINE_PATHS)) {
            return $next($request);
        }

        // The browser session's person, as EnsureCompanyEntitled reads them: on Jetstream's pages the route's own
        // sign-in check runs after this.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team, and their own workspace opens the next time the current team is read; roles read
            // earlier in this request are read again.
            $user->unsetRelation('currentTeam');
            app(AccessResolver::class)->flush();
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /** As EnsureCompanyEntitled tells it: Livewire hands a persistent middleware a copy of the page's request. */
    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Livewire throws away any answer of a persistent middleware that is not a redirect (see
        // EnsureCompanyEntitled), so only an exception stops the update; a 401 tells it the session is over.
        if (app(HandleRequests::class)->isLivewireRoute()) {
            abort(401, 'Unauthenticated.');
        }

        if ($request->expectsJson() || $this->isLivewire($request)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
