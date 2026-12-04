<?php

declare(strict_types=1);

namespace App\Support;

use App\Notifications\AssetsNotification;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Small, failure-proof helpers the layouts lean on. Everything here must keep working when the database or session is down
 * (the error pages render through the same layouts), so each lookup is wrapped and falls back to a harmless value.
 */
final class Shell
{
    /**
     * Browser chrome colours for <meta name="theme-color">. A meta tag cannot read CSS variables, so they live here; a test
     * checks they equal --ground in resources/css/tokens.css.
     */
    public const THEME_COLOR_LIGHT = '#f3f3f0';

    public const THEME_COLOR_DARK = '#14161a';

    /**
     * URL for a named route, or '#' while that route is not registered yet, so the navigation renders before the feature
     * pages exist. Use assets_pending() beside it to mark the link, so a pending link is visible in the DOM.
     *
     * @param  array<string, mixed>|string|int  $parameters
     */
    public static function route(string $name, mixed $parameters = []): string
    {
        return Route::has($name) ? route($name, $parameters) : '#';
    }

    /**
     * The first registered route among several names, as ['url' => ..., 'name' => the name used or the first name when none exists]. Nothing registered gives '#'.
     *
     * @param  list<string>  $names
     * @param  array<string, mixed>|string|int  $parameters
     * @return array{url: string, name: string}
     */
    public static function first(array $names, mixed $parameters = []): array
    {
        foreach ($names as $name) {
            if (Route::has($name)) {
                return ['url' => route($name, $parameters), 'name' => $name];
            }
        }

        return ['url' => '#', 'name' => $names[0] ?? ''];
    }

    public static function routeExists(string $name): bool
    {
        return Route::has($name);
    }

    /** The current route name matches one of these (dot patterns allowed: 'assets.*'). */
    public static function active(string|array $patterns): bool
    {
        $current = Route::currentRouteName();

        return $current !== null && request()->routeIs(...(array) $patterns);
    }

    /** Unread notifications for the signed-in user, 0 for guests or when the table is unreachable. */
    public static function unreadNotifications(): int
    {
        try {
            return (int) (($user = request()->user()) === null ? 0 : AssetsNotification::inOrganisation($user->unreadNotifications(), CurrentOrganisation::id())->count());
        } catch (Throwable) {
            return 0;
        }
    }

    /** What the environment badge says, or null in production. */
    public static function testModeLabel(): ?string
    {
        try {
            if (! app()->environment('production')) {
                return 'Not production: '.app()->environment().' environment';
            }
        } catch (Throwable) {
            // The shell must render whatever happens.
        }

        return null;
    }

    /** First letters of a name, for the avatar. */
    public static function initials(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $letters = '';
        foreach (array_slice(array_filter($parts), 0, 2) as $part) {
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $letters !== '' ? $letters : '?';
    }

    /** The per-request CSP nonce set by SecurityHeaders, or '' when none (console, tests that skip the middleware). */
    public static function nonce(): string
    {
        try {
            return (string) (request()->attributes->get('csp_nonce') ?? '');
        } catch (Throwable) {
            return '';
        }
    }
}
