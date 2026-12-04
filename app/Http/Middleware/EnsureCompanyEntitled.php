<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\EntitlementClient;
use App\Support\EntitlementRefusal;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in area honours the company's entitlement (R-50).
 *
 * InfoDot decides whether a company holds Dot.Assets. A person who is already signed in must stop working when that
 * ends, so each request in the signed-in area asks (through a ten-minute cache) whether the company whose register is
 * being opened still holds the platform. A clear "no" answers with the plain refusal page and HTTP 403: nothing is
 * read from or written to the register. A failure to get an answer uses the last clear answer under six hours old; with none, outside local development and tests, the
 * area answers 503 (EA round 2 F5) rather than opening.
 *
 * R-61: when InfoDot has switched Dot.Assets off (maintenance, unavailable) the signed-in area answers 503 with InfoDot's
 * message, Retry-After 60 and no-store, ahead of the company check and whatever the company holds. The exemptions below
 * still apply: a person's own account and data rights stay open. The public pages carry no sign-in check and are never touched.
 * A Livewire update gets a real JSON 503 (Livewire discards a page returned by a persistent middleware). Nothing is deleted or changed.
 *
 * It sits on the signed-in route group (routes/web.php) and on Jetstream's own pages (config/jetstream.php), and is
 * a Livewire persistent middleware, so component updates from those pages are checked too. * sign-out, the handoff receiver, health checks, or the API.
 */
class EnsureCompanyEntitled
{
    /**
     * Routes inside the checked groups that keep working for a person whose company is refused: switching company, the
     * person's own account and data rights.
     */
    private const EXEMPT = [
        'current-team.update', // switching to another company
        'profile.show',        // the person's own account
        'terms.show', 'policy.show', 'team-invitations.accept',
        'account.privacy', 'account.privacy.*', // seeing and exporting one's own data (registered when the privacy page exists)
    ];

    /** Session key: redeem's `entitled` for the person's personal workspace, remembered at sign-in (absent: not set). */
    public const PERSONAL = 'infodot.personal_entitled';

    public function __construct(private readonly EntitlementClient $entitlements) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->entitlements->enabled() || $request->routeIs(...self::EXEMPT)) {
            return $next($request);
        }

        $user = $request->user() ?? Auth::guard('web')->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $team = $this->company($request, $user);

        // A personal workspace, or a team InfoDot does not know: the read endpoint is never asked. What InfoDot said
        // about the person's personal workspace at sign-in decides: exactly false is a refusal (individuals hold
        // the free core only); true, or nothing remembered, carries on.
        if (! $team) {
            return $next($request);
        }

        // EA round 2 F1: outside local development and tests, a company InfoDot does not know holds no register at all.
        if (! $team->personal_team && ! $team->isInfoDotCompany()) {
            return $this->refuse($request, fn () => EntitlementRefusal::response(
                'company_required',
                null,
                $user->allTeams()->reject(fn ($other) => $other->id === $team->id || ! $other->isInfoDotCompany()),
            ));
        }

        if ($team->personal_team || blank($team->infodot_team_uuid)) {
            if (! $request->hasSession() || $request->session()->get(self::PERSONAL) !== false) {
                return $next($request);
            }

            return $this->refuse($request, fn () => EntitlementRefusal::response(
                'company_required',
                null,
                $user->allTeams()->reject(fn ($other) => $other->id === $team->id || $other->personal_team || blank($other->infodot_team_uuid)),
            ));
        }

        $answer = $this->entitlements->forCompany((string) $team->infodot_team_uuid);

        // R-61: a platform InfoDot has switched off is off for everyone, whatever the company holds. Checked before what it holds.
        if ($answer !== null && $answer['available'] === false) {
            return $this->unavailable($request, $answer['message']);
        }

        // EA round 2 F5: the last clear answer under six hours old stands in while InfoDot cannot be reached (EntitlementClient). With none at
        // all, nobody knows whether the company is licensed, so (when the platform is set up to ask InfoDot, outside local development and tests) the signed-in area waits instead of opening.
        if ($answer === null && $this->entitlements->configured() && ! app()->environment(['local', 'testing'])) {
            return $this->unavailable($request, 'Dot.Assets could not check your company\'s licence with InfoDot just now. Nothing has been changed. Try again in a minute.');
        }

        if ($answer === null || $answer['entitled'] === true) {
            return $next($request);
        }

        return $this->refuse($request, fn () => EntitlementRefusal::response(
            $answer['status'],
            $team->name,
            // Someone whose personal workspace InfoDot refused is not offered it (or any team InfoDot does not know) as a way round.
            $user->allTeams()->reject(fn ($other) => $other->id === $team->id
                || ($request->hasSession() && $request->session()->get(self::PERSONAL) === false && ($other->personal_team || blank($other->infodot_team_uuid)))),
        ));
    }

    /** 503 with InfoDot's message and nothing else: no record is read, changed or deleted, and the person is not signed out. */
    private function unavailable(Request $request, ?string $message): Response
    {
        $message ??= 'Dot.Assets is temporarily unavailable.';
        $headers = ['Retry-After' => '60', 'Cache-Control' => 'no-store, private'];

        if ($request->expectsJson() || $this->isLivewire($request)) {
            $json = response()->json(['message' => $message, 'reason' => 'platform_unavailable'], 503, $headers);

            // Thrown, so a Livewire update gets exactly this and no component runs.
            if ($this->isLivewire($request)) {
                throw new HttpResponseException($json);
            }

            return $json;
        }

        return response()->view('errors.platform-unavailable', ['message' => $message], 503, $headers);
    }

    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire') || $request->is('livewire/*', 'livewire-*/*');
    }

    /**
     * Livewire throws away any non-redirect response a persistent middleware returns, so a refusal page would let a
     * component update run. On a Livewire update the refusal must abort: nothing runs and no component comes back.
     */
    private function refuse(Request $request, Closure $page): Response
    {
        if ($this->isLivewire($request)) {
            abort(403);
        }

        return $page();
    }

    /** The company whose register this request opens: the one in the address when the person belongs to it, else their current one. */
    private function company(Request $request, User $user): ?Team
    {
        $named = $request->route('team');

        if (is_scalar($named)) {
            $named = $user->allTeams()->firstWhere('id', (int) $named);
        }

        if ($named instanceof Team && $user->belongsToTeam($named)) {
            return $named;
        }

        $current = $user->currentTeam;

        return $current instanceof Team ? $current : null;
    }
}
