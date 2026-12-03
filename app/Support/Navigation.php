<?php

namespace App\Support;

use Throwable;

/**
 * The navigation as data. Each item names the route it wants (`route`), the icon, and which route names mark it as the current page
 * (`match`). The layouts render these through Shell::first(), so an unregistered route gives href="#" and data-pending-route, never an exception.
 */
final class Navigation
{
    /** @return list<array{label: string, route: string, alt?: list<string>, icon: string, match: list<string>}> */
    public static function desk(): array
    {
        return [
            ['label' => 'Overview', 'route' => 'dashboard', 'icon' => 'home', 'match' => ['dashboard']],
            ['label' => 'Profile and security', 'route' => 'profile.show', 'icon' => 'user', 'match' => ['profile.*', 'teams.*', 'api-tokens.*']],
        ];
    }

    /**
     * Footer columns: the real legal routes.
     *
     * @return list<array{title: string, links: list<array{label: string, route: string, alt?: list<string>}>}>
     */
    public static function footer(): array
    {
        return [
            ['title' => 'Legal', 'links' => [
                ['label' => 'Privacy policy', 'route' => 'policy.show'],
                ['label' => 'Terms of service', 'route' => 'terms.show'],
                ['label' => 'Cookie policy', 'route' => 'cookies'],
            ]],
        ];
    }

    /**
     * The InfoDot uuid of the company the platform switcher is drawn for: the signed-in person's current company, resolved the way the
     * entitlement check resolves it. A personal workspace, a team InfoDot does not know, and any failure give null.
     */
    public static function switcherCompany(?object $user = null): ?string
    {
        try {
            $user ??= request()->user();
            $team = $user?->currentTeam;

            if (! $team || $team->personal_team || blank($team->infodot_team_uuid)) {
                return null;
            }

            return (string) $team->infodot_team_uuid;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The signed-in user, for the account menu. Safe when the database is down.
     *
     * @return array{user: ?object}
     */
    public static function viewer(): array
    {
        $user = null;

        try {
            $user = request()->user();
        } catch (Throwable) {
            // The shell must render with the session or database down.
        }

        return ['user' => $user];
    }
}
