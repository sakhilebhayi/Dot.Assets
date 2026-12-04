<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Route;

/**
 * Where the "Sign in" and "Create account" entry points of the signed-out pages go. With DOTSSO_ENABLED they go straight
 * to the central sign-in; otherwise they behave exactly as before. The interception in the shared package would catch
 * /login and /register anyway, so this saves the hop and, on the public shop pages, keeps the page the person was on.
 */
class CentralSignIn
{
    public static function active(): bool
    {
        return (bool) config('dotsso.enabled') && ! (bool) config('dotsso.allow_local_login');
    }

    /** The plain start of the central sign-in (no page to return to), or the local login while the flag is off. */
    public static function start(): string
    {
        return self::active() ? route('dotsso.login') : route('login');
    }

    /** "Sign in": the central sign-in, coming back to the current page when this is a public page (GET) . */
    public static function login(): string
    {
        if (! self::active()) {
            return route('login');
        }

        $request = request();

        return $request->isMethod('GET') && ! $request->is('login', 'register', 'sso/*', 'sign-in')
            ? route('sign-in', ['return' => $request->getRequestUri()])
            : route('dotsso.login');
    }

    /**
     * Where "Create account" goes. With the central sign-in on it opens InfoDot's registration. Otherwise it is the local
     * register page when public sign-up is open (ALLOW_REGISTRATION), and the sign-in page when it is closed: the route does
     * not exist then, and asking for it by name made every signed-out page a 500.
     */
    public static function register(?string $fallback = null): string
    {
        if (self::active()) {
            return route('dotsso.login', ['screen' => 'register']);
        }

        return $fallback ?? (Route::has('register') ? route('register') : self::login());
    }
}
