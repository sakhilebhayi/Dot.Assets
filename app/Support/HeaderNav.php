<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What the shared dot-ui header (<x-dot.header>) is given, as data. One place, so every layout agrees and a test can read it.
 * Links go through Shell::first(): a route that is not registered yet gives href="#" with data-pending-route, never an exception.
 */
final class HeaderNav
{
    /** @param  list<string>  $names */
    private static function link(string $label, array $names, bool $current = false): array
    {
        $r = Shell::first($names);

        return ['label' => $label, 'href' => $r['url'], 'current' => $current, 'attrs' => $r['url'] === '#' ? ['data-pending-route' => $r['name']] : []];
    }

    /**
     * The primary items of the bar: only the signed-in person has any.
     *
     * @param  array{user: ?object}  $viewer
     * @return list<array<string, mixed>>
     */
    public static function primary(array $viewer): array
    {
        if (! $viewer['user']) {
            return [];
        }

        return [self::link('Overview', ['dashboard'], request()->routeIs('dashboard'))];
    }

    /**
     * The account menu: links, theme and sign out.
     *
     * @param  array{user: ?object}  $viewer
     * @return array<string, mixed>|null
     */
    public static function account(array $viewer): ?array
    {
        $user = $viewer['user'];

        if (! $user) {
            return null;
        }

        return [
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'links' => [
                self::link('Overview', ['dashboard'], request()->routeIs('dashboard')),
                self::link('Profile and security', ['profile.show'], request()->routeIs('profile.*')),
            ],
            'signOut' => ['action' => route('logout')],
            'theme' => true,
        ];
    }

    /**
     * The signed-out pair. Sign-up is closed locally (accounts come from InfoDot), so only "Sign in" is offered while the central
     * sign-in is off. With DOTSSO_ENABLED "Create account" is offered too and opens InfoDot's registration.
     *
     * @return array<string, array<string, string>>
     */
    public static function guest(): array
    {
        $guest = ['login' => ['label' => 'Sign in', 'href' => CentralSignIn::login()]];

        if (CentralSignIn::active()) {
            $guest['register'] = ['label' => 'Create account', 'href' => CentralSignIn::register(route('register'))];
        }

        return $guest;
    }
}
