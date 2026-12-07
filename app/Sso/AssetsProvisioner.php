<?php

declare(strict_types=1);

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Assets's users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings or tokens. With
 * Dot Connect switched on (R-81) the person joins the companies InfoDot lists for them after signing in, through the
 * same sync the older sign-in uses; with it off no team membership is touched.
 */
class AssetsProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // Real data for the seller trust ladder ("signs in through InfoDot"): the old receiver stamps it on every InfoDot sign-in,
        // so this path does too (and the claim flow ends here as well). Never inferred from a local-only sign-in.
        if ($user instanceof User) {
            $user->forceFill(['infodot_signed_in_at' => now()])->save();
        }

        // Company teams are not in the OIDC token: the personal workspace is made at creation. R-81: with Dot Connect
        // on the companies are read from InfoDot here (followBusinessContext); with it off nothing happens.
        if ($user instanceof User) {
            $this->followBusinessContext($user);
        }
    }

    /**
     * R-81: with Connect on, the companies InfoDot lists are joined now and the person opens in the business they are
     * working in. With Connect off this reads nothing. If InfoDot cannot be asked they land where they were, and their
     * next page asks again.
     */
    private function followBusinessContext(User $user): void
    {
        try {
            app(FollowInfoDotContext::class)($user, atSignIn: true);
            $user->unsetRelation('currentTeam');
        } catch (ConnectUnavailable $e) {
            Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }
}
