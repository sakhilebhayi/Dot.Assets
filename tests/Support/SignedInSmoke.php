<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * The signed-in smoke check: open every page as the person who is meant to see it and compare the answer with the one expected. Used two ways:
 *
 *   - Tests\Feature\Audit\SignedInSmokeTest runs it in the normal suite (routes as the suite has them);
 *   - tests/Support/signed-in-smoke.sh runs it with `route:cache`, `config:cache` and `event:cache` all active, which is how production
 *     runs (tests/Support/signed-in-smoke.php drives it).
 *
 * pages() lists what is opened; uncoveredRoutes() lists authenticated GET routes that are neither opened nor deliberately skipped,
 * so a new page cannot be forgotten.
 */
final class SignedInSmoke
{
    /** Authenticated GET routes that are deliberately not opened, and why. */
    private const SKIPPED = [
        'sso/claim' => 'needs a claim in the session',
        'user/confirm-password' => 'Fortify password confirmation; covered by PasswordConfirmationTest',
        'user/confirmed-password-status' => 'Fortify JSON endpoint; covered by PasswordConfirmationTest',
        'user/two-factor-qr-code' => 'needs two-factor enabled; covered by TwoFactorAuthenticationSettingsTest',
        'user/two-factor-secret-key' => 'needs two-factor enabled; covered by TwoFactorAuthenticationSettingsTest',
        'user/two-factor-recovery-codes' => 'needs two-factor enabled; covered by TwoFactorAuthenticationSettingsTest',
        'teams/{team}' => 'needs a team id; covered by UpdateTeamNameTest and the team tests',
        'team-invitations/{invitation}' => 'a signed link; covered by InviteTeamMemberTest',
    ];

    /** @var list<int> */
    private array $created = [];

    /** @return array<string, User> */
    public function seed(): array
    {
        $member = User::factory()->withPersonalTeam()->create(['name' => 'Smoke Member', 'email' => 'smoke-member-'.uniqid().'@example.test']);
        $member->forceFill(['email_verified_at' => now()])->save();
        $this->created[] = $member->id;

        return ['member' => $member->fresh()];
    }

    public function forget(): void
    {
        if ($this->created !== []) {
            User::query()->whereIn('id', $this->created)->each(function (User $user): void {
                $user->teams()->detach();
                $user->ownedTeams()->delete();
                $user->delete();
            });
        }

        $this->created = [];
    }

    /** @return list<array{who: string, uri: string, expect?: int}> */
    public function pages(): array
    {
        return [
            ['who' => 'guest', 'uri' => '/'],
            ['who' => 'guest', 'uri' => '/up'],
            ['who' => 'guest', 'uri' => '/ready'],
            ['who' => 'guest', 'uri' => '/login'],
            ['who' => 'guest', 'uri' => '/forgot-password'],
            ['who' => 'guest', 'uri' => '/cookies'],
            ['who' => 'guest', 'uri' => '/terms-of-service'],
            ['who' => 'guest', 'uri' => '/privacy-policy'],
            ['who' => 'guest', 'uri' => '/no-such-page', 'expect' => 404],
            ['who' => 'guest', 'uri' => '/dashboard', 'expect' => 302],
            ['who' => 'member', 'uri' => '/dashboard'],
            ['who' => 'member', 'uri' => '/user/profile'],
            ['who' => 'member', 'uri' => '/teams/create'],
            ['who' => 'member', 'uri' => '/', 'expect' => 302],
        ];
    }

    /** @return list<string> authenticated GET routes nobody opens */
    public function uncoveredRoutes(): array
    {
        $opened = array_map(fn (array $page) => $this->pattern($page['uri']), $this->pages());
        $uncovered = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $needsLogin = collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (str_contains($m, 'Authenticate') || str_starts_with($m, 'auth')) && ! str_contains($m, 'RedirectIfAuthenticated'));

            if (! $needsLogin || array_key_exists($route->uri(), self::SKIPPED)) {
                continue;
            }

            if (! in_array($this->pattern('/'.$route->uri()), $opened, true)) {
                $uncovered[] = $route->uri();
            }
        }

        return array_values(array_unique($uncovered));
    }

    /** "/teams/12/edit" -> "teams/{}/edit" so URIs and route patterns compare. */
    private function pattern(string $uri): string
    {
        $path = trim((string) strtok($uri, '?'), '/');

        return (string) preg_replace(['/\{[^}]+\}/', '/(?<=\/|^)\d+(?=\/|$)/'], '{}', $path);
    }
}
