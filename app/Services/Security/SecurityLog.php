<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\CurrentOrganisation;
use App\Support\OperatorAlert;
use Illuminate\Http\Request;
use Throwable;

/**
 * The security log (spec sections 27 and 28): failed sign-ins, refused requests (a person reached for something their role does not allow) and ended sessions. A row holds
 * the kind, who (when known), the organisation, a short detail and a keyed hash of the address, never the address itself and never a password or token. Writing it can never
 * break the request it describes. Ten refusals by one person in ten minutes raise one critical alert (a person probing, or a broken link in the app).
 */
class SecurityLog
{
    public const FAILED_SIGN_IN = 'sign_in_failed';

    public const DENIED = 'access_denied';

    public const SESSION_ENDED = 'session_ended';

    public function record(string $kind, ?User $user, ?string $detail = null, ?Request $request = null): void
    {
        try {
            $request ??= request();
            SecurityEvent::query()->create([
                'organisation_id' => $user !== null ? CurrentOrganisation::forUser($user)?->getKey() : CurrentOrganisation::id(), 'user_id' => $user?->getKey(), 'kind' => $kind,
                'detail' => $detail === null ? null : mb_substr($detail, 0, 190), 'ip_hash' => $request->ip() ? hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')) : null,
            ]);

            if ($kind === self::DENIED && $user !== null && SecurityEvent::query()->where('user_id', $user->getKey())->where('kind', self::DENIED)->where('created_at', '>=', now()->subMinutes(10))->count() === 10) {
                OperatorAlert::raise('A person was refused ten times in ten minutes', 'User '.$user->getKey().' was refused 10 times in 10 minutes. See the security log.');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A refused request, named by what was asked for (the route name or the path), never by its query string. */
    public function denied(Request $request): void
    {
        // Only this app's own person is named (as the failed sign-in line does it): anything else signed in is logged without a person, never a failed refusal.
        $user = $request->user();

        $this->record(self::DENIED, $user instanceof User ? $user : null, ($request->route()?->getName() ?: $request->path()).' ('.$request->method().')', $request);
    }
}
