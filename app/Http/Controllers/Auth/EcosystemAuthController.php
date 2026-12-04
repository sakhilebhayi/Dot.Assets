<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\User;
use App\Services\InfoDot\IdentityClient;
use App\Services\InfoDot\InfoDotUnavailable;
use App\Support\CentralSignIn;
use App\Support\EntitlementRefusal;
use Dot\SsoClient\Support\ClaimService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EcosystemAuthController extends Controller
{
    /** A GET (an old link with the token in the URL) is not honoured: the token is never read. */
    public function legacy(): RedirectResponse
    {
        return redirect()->to(CentralSignIn::start());
    }

    /**
     * Sign-in from InfoDot. The token arrives in the POST body of a form InfoDot's launch page posts here, so it
     * is never in a URL (address bar, history, access logs, Referer). A refused sign-in lands on the plain login
     * page: the credential is not shown, echoed, flashed or logged. A GET with ?token= is no longer honoured
     * (the route sends it to the login page), and a token in the query string of a POST is ignored.
     */
    public function handle(Request $request): Response
    {
        if ($request->isMethod('post') && ! $this->postedFromInfoDot($request)) {
            return $this->refused();
        }

        try {
            return app()->call([$this, 'redeem'], ['request' => $request]);
        } catch (HttpExceptionInterface $e) {
            return $this->refused($e->getStatusCode() === 503);
        }
    }

    /**
     * Login CSRF: a form on another site could sign a visitor in as someone else (the attacker's own valid
     * token). A browser names the page that posted a cross-site form in Origin, so only InfoDot's launch page is
     * accepted: exactly InfoDot's origin (from the redeem URL, else the SSO issuer), never a sibling subdomain.
     */
    private function postedFromInfoDot(Request $request): bool
    {
        $origin = (string) $request->headers->get('Origin', '');
        $host = $origin !== '' && $origin !== 'null'
            ? parse_url($origin, PHP_URL_HOST)
            : parse_url((string) $request->headers->get('Referer', ''), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            // EA-8 S-4: 'same-site' would also admit a sibling subdomain; only this origin's own form posts count when no Origin or Referer came.
            return $request->headers->get('Sec-Fetch-Site') === 'same-origin';
        }

        $infodot = self::infoDotHost();

        // EA-1 S-06: exactly InfoDot's own origin, never a sibling subdomain; with no InfoDot address known, nothing.
        return $infodot !== null && strtolower($host) === $infodot;
    }

    /** InfoDot's host: from the redeem URL, else from the SSO issuer. Null when neither is configured. */
    private static function infoDotHost(): ?string
    {
        foreach ([config('ecosystem.infodot.redeem_url'), config('dotsso.issuer')] as $url) {
            $host = parse_url((string) $url, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                return strtolower($host);
            }
        }

        return null;
    }

    private function refused(bool $unavailable = false): RedirectResponse
    {
        return redirect(CentralSignIn::start(), 303)->with('status', $unavailable
            ? 'Sign-in through InfoDot is unavailable right now. Please try again in a moment.'
            : 'We could not sign you in through InfoDot. Please open this app again from InfoDot.');
    }

    public function redeem(Request $request, IdentityClient $infoDot, ProvisionUserFromInfoDot $provision, SyncTeamsFromInfoDot $syncTeams): Response
    {
        $token = $request->post('token');

        // A missing, empty or array token (?token[]=x) is a plain refusal, never a 500.
        abort_unless(is_string($token) && $token !== '', 403);

        $user = $this->userFromLocalToken($token);
        $identity = null;

        // Production gives each Dot app its own database, so InfoDot's token is not
        // in ours: ask InfoDot to prove it.
        if (! $user && $infoDot->enabled()) {
            try {
                $identity = $infoDot->redeem($token);
            } catch (InfoDotUnavailable) {
                abort(503, 'Sign-in through InfoDot is unavailable right now. Please try again in a moment.');
            }

            // R-50: InfoDot marks each company with whether it holds this platform. When it says none does, nobody
            // is signed in and nothing is created: the person gets the plain page that says so.
            if ($identity && ($refusal = $this->nothingEntitled($identity)) !== null) {
                return EntitlementRefusal::response($refusal['reason'], $refusal['company']);
            }

            try {
                $user = $identity ? $provision($identity) : null;
            } catch (ClaimRequired $claim) {
                // R-54: an unverified or unlinked local account holds this address. Its password is NOT replaced; the person
                // proves the address with a code first (the shared package's claim flow).
                $raw = $request->post('redirect');

                return app(ClaimService::class)->begin(
                    $request,
                    $claim->user,
                    $claim->claims,
                    $this->safeRedirect($raw) !== null ? (string) $raw : null,
                    '',
                );
            }

            if ($user) {
                $syncTeams($user, $identity);
            }
        }

        abort_if(! $user, 403);

        // Real data about InfoDot sign-in: recorded only here, never inferred.
        $user->forceFill(['infodot_signed_in_at' => now()])->save();

        Auth::login($user);
        $request->session()->regenerate();

        // R-50: what InfoDot said about the person's personal workspace for this platform is kept with the sign-in so
        // the local personal team is not a way round the company's entitlement. No key: nothing is remembered.
        $personal = collect($identity['teams'] ?? [])->first(fn ($t) => ($t['personal'] ?? false) === true);

        if (is_array($personal) && array_key_exists('entitled', $personal)) {
            $request->session()->put(EnsureCompanyEntitled::PERSONAL, $personal['entitled'] === true);
        } else {
            $request->session()->forget(EnsureCompanyEntitled::PERSONAL);
        }

        return redirect($this->safeRedirect($request->post('redirect')) ?? route('dashboard'));
    }

    /**
     * The reason and company to name when InfoDot answered and no company in the answer holds this platform. Null
     * when at least one does, or when any company comes without the `entitled` key (an InfoDot from before R-50,
     * where absence is not a refusal).
     *
     * @param  array<string, mixed>  $identity
     * @return array{reason: string, company: ?string}|null
     */
    private function nothingEntitled(array $identity): ?array
    {
        $teams = collect($identity['teams'] ?? [])->filter(fn ($t) => is_array($t))->values();

        if ($teams->isEmpty() || $teams->contains(fn ($t) => ! array_key_exists('entitled', $t) || $t['entitled'] === true)) {
            return null;
        }

        $active = $identity['current_team_uuid'] ?? null;
        $about = $teams->first(fn ($t) => $active !== null && ($t['uuid'] ?? null) === $active && ! ($t['personal'] ?? false))
            ?? $teams->first(fn ($t) => ! ($t['personal'] ?? false))
            ?? $teams->first();

        return [
            'reason' => is_string($about['access'] ?? null) ? $about['access'] : '',
            'company' => ($about['personal'] ?? false) || ! is_string($about['name'] ?? null) ? null : $about['name'],
        ];
    }

    /**
     * A deep link from InfoDot may name a page to open. Only a single-slash, same-site path is
     * honoured: no scheme or host, no '//' or backslash (browsers read those as another site),
     * no '..' and no control characters, also after percent-decoding. Anything else is ignored.
     */
    private function safeRedirect(mixed $redirect): ?string
    {
        if (! is_string($redirect) || ! preg_match('#^/[A-Za-z0-9/_\-.~%?=&+,:\#]*$#', $redirect)) {
            return null;
        }

        foreach ([$redirect, rawurldecode($redirect)] as $candidate) {
            if (! str_starts_with($candidate, '/') || str_contains($candidate, '//') || str_contains($candidate, '..') || str_contains($candidate, '\\') || preg_match('/[\x00-\x1F\x7F]/', $candidate)) {
                return null;
            }
        }

        return $redirect;
    }

    /** A token minted in a database we share (the original design): found, checked, spent. */
    private function userFromLocalToken(string $token): ?User
    {
        $accessToken = Sanctum::$personalAccessTokenModel::findToken($token);

        if (
            ! $accessToken
            || ! $accessToken->can('ecosystem:read')
            || ($accessToken->expires_at && $accessToken->expires_at->isPast())
        ) {
            return null;
        }

        $user = $accessToken->tokenable;
        $accessToken->delete();

        return $user instanceof User ? $user : null;
    }
}
