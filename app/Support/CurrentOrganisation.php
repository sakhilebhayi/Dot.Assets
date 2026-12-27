<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Which organisation (InfoDot company) the code is working for. Everything in the register is filtered by this (App\Models\Concerns\BelongsToOrganisation),
 * and it FAILS CLOSED: with no organisation, a query returns nothing and a write is refused. It comes from the signed-in person's current company, and only
 * when that person actually belongs to it and it is a company (a personal workspace holds no register). Queue jobs and commands have no person, so they
 * name the organisation explicitly with run().
 */
final class CurrentOrganisation
{
    /** @var list<int> */
    private static array $forced = [];

    /** The organisation id, or null when there is none (queries then return nothing). */
    public static function id(): ?int
    {
        if (self::$forced !== []) {
            return end(self::$forced);
        }

        $user = Auth::guard('web')->user() ?? Auth::user();

        return $user instanceof User ? self::forUser($user)?->getKey() : null;
    }

    public static function forUser(User $user): ?Team
    {
        $team = $user->currentTeam;

        if (! $team instanceof Team || ! $team->isInfoDotCompany() || ! $user->belongsToTeam($team)) {
            return null;
        }

        return $team;
    }

    /**
     * Work for one named organisation: an import, a command, a queued job, a test. The only sanctioned way to read or write the register without a person.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(int $organisationId, callable $callback): mixed
    {
        self::$forced[] = $organisationId;

        try {
            return $callback();
        } finally {
            array_pop(self::$forced);
        }
    }

    public static function reset(): void
    {
        self::$forced = [];
    }

    /** The symbol printed before an amount in this organisation (its own setting, else the installation's). */
    public static function currencySymbol(): string
    {
        $id = self::id();

        if ($id === null) {
            return (string) config('assets.currency_symbol', 'R');
        }

        return self::currencyOf($id)[1];
    }

    public static function currencyCode(): string
    {
        $id = self::id();

        return $id === null ? 'ZAR' : self::currencyOf($id)[0];
    }

    public static function forgetCurrency(): void
    {
        app('assets.currency')->exchangeArray([]);
    }

    /**
     * Looked up once per request, job or command (a scoped container instance, so a worker never keeps a symbol that was changed meanwhile).
     *
     * @return array{string, string}
     */
    private static function currencyOf(int $id): array
    {
        $cache = app('assets.currency');

        return $cache[$id] ??= self::lookupCurrency($id);
    }

    /** @return array{string, string} */
    private static function lookupCurrency(int $id): array
    {
        $team = Team::query()->find($id, ['id', 'currency_code', 'currency_symbol']);

        return [(string) ($team?->currency_code ?: 'ZAR'), (string) ($team?->currency_symbol ?: config('assets.currency_symbol', 'R'))];
    }
}
