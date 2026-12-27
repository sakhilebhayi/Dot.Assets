<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\Security\Sessions;
use App\Support\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The security log, the active sessions and the real security settings (spec section 27). Sign-in is InfoDot's, and the page says so. */
class SecurityController extends Controller
{
    public function __construct(private readonly Sessions $sessions) {}

    public function index(Request $request): View
    {
        $kind = in_array($request->query('kind'), ['sign_in_failed', 'access_denied', 'session_ended'], true) ? (string) $request->query('kind') : null;

        $events = SecurityEvent::query()->when($kind, fn ($q) => $q->where('kind', $kind))->where(fn ($q) => $q->where('organisation_id', CurrentOrganisation::id())->orWhereNull('organisation_id'))->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();

        return view('operations.security', [
            'events' => $events,
            'kind' => $kind, 'sessions' => $this->sessions->active($request->session()->getId()), 'sessionsAvailable' => $this->sessions->available(), 'manage' => $request->user()->can('security-manage'),
            // Only the people on the events shown on this page, so a name from another company is never even read.
            'names' => User::query()->whereIn('id', $events->getCollection()->pluck('user_id')->filter()->unique()->values())->pluck('name', 'id'),
            'settings' => [
                'Sign-in' => 'Through InfoDot only. Passwords, two-factor and recovery are InfoDot\'s; Dot.Assets never sees a password.',
                'Session lifetime' => config('session.lifetime').' minutes of inactivity',
                'Session storage' => (string) config('session.driver').((bool) config('session.encrypt') ? ', encrypted' : ', not encrypted'),
                'Cookies' => (config('session.secure') ? 'Secure only' : 'Not marked secure').', same-site '.(string) config('session.same_site'),
                'Trusted hosts' => count((array) config('security.trusted_hosts')) === 0 ? 'The application address only' : implode(', ', (array) config('security.trusted_hosts')),
                'Trusted proxies' => count((array) config('security.trusted_proxies')) === 0 ? 'None' : implode(', ', (array) config('security.trusted_proxies')),
                'Content-Security-Policy' => config('security.csp_report_only') ? 'Report only' : 'Enforced',
                'API tokens' => 'Per person, per company, shown once, stored as a hash, up to a year (see Integrations).',
            ],
        ]);
    }

    public function end(Request $request, string $session): RedirectResponse
    {
        if ($session === $request->session()->getId()) {
            return back()->withErrors(['security' => 'That is your own session. Sign out from the account menu.']);
        }

        return $this->sessions->end($request->user(), $session)
            ? back()->with('status', 'The session is ended. That person is signed out on their next request.')
            : back()->withErrors(['security' => 'That session is gone, or it is not one of this organisation\'s people.']);
    }
}
