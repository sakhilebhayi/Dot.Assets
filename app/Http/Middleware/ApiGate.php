<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Permission;
use App\Models\ApiRequestLog;
use App\Models\PersonalAccessToken;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Security\SecurityLog;
use App\Support\CurrentOrganisation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The door of every API route: `api.gate:assets.view`. Four things must all be true, or the answer is 401 or 403 and nothing runs:
 *
 *  1. the request carries a token that is real, unexpired and made for ONE organisation (a session cookie is never accepted);
 *  2. the token's owner still belongs to that organisation;
 *  3. the token itself carries the permission (a token is a narrowing of its owner, never more);
 *  4. the owner's role in that organisation still grants it (revoking the role revokes every token at once).
 *
 * The organisation is then put in place for the rest of the request, so every query is filtered by it exactly as on the screens. One line per request is kept
 * (method, path without the query string, status, time); no body and no token.
 */
class ApiGate
{
    public function __construct(private readonly AccessResolver $access) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        // "token" means any valid token will do (the "who am I" endpoint); anything else names the one permission the route needs.
        $required = $permission === 'token' ? null : Permission::tryFrom($permission);

        if (! $user instanceof User || ! $token instanceof PersonalAccessToken || $token->organisation_id === null || ($required === null && $permission !== 'token')) {
            return $this->refuse(401, 'Send a valid API token as "Authorization: Bearer <token>".');
        }

        $team = Team::query()->find($token->organisation_id);

        if ($team === null || $team->personal_team || ! $user->belongsToTeam($team)) {
            return $this->refuse(401, 'This token is no longer valid for its organisation.');
        }

        $started = microtime(true);

        return CurrentOrganisation::run((int) $team->getKey(), function () use ($request, $next, $user, $token, $required, $started): Response {
            if ($required !== null && (! $token->can($required->value) || ! $this->access->can($user, $required))) {
                app(SecurityLog::class)->denied($request);
                $response = $this->refuse(403, 'This token cannot do that.');
            } else {
                $response = $next($request);
            }

            $this->log($request, $response, $token, $user, $started);
            $response->headers->set('X-API-Version', '1');

            return $response;
        });
    }

    private function refuse(int $status, string $message): Response
    {
        return response()->json(['error' => ['status' => $status, 'message' => $message]], $status, $status === 401 ? ['WWW-Authenticate' => 'Bearer'] : []);
    }

    private function log(Request $request, Response $response, PersonalAccessToken $token, User $user, float $started): void
    {
        try {
            ApiRequestLog::query()->create([
                'token_id' => $token->getKey(), 'user_id' => $user->getKey(), 'method' => $request->method(), 'path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 190),
                'status' => $response->getStatusCode(), 'duration_ms' => (int) round((microtime(true) - $started) * 1000), 'ip_hash' => $request->ip() ? hash('sha256', $request->ip().'|'.config('app.key')) : null,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
