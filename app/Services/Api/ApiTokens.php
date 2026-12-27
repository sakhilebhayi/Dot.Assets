<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\Permission;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;

/**
 * Making and revoking API tokens (spec section 31). A token belongs to one person AND one organisation, lists the permissions it may use (never more than the
 * person holds today, never anything outside the API list), expires (90 days unless a shorter or longer time up to a year is chosen) and is shown once. Only its hash
 * is stored. Making and revoking are audited; the token itself never is.
 */
class ApiTokens
{
    public const DEFAULT_DAYS = 90;

    public const MAX_DAYS = 365;

    public const MAX_LIVE = 10;

    public function __construct(private readonly AccessResolver $access, private readonly AuditLog $audit) {}

    /**
     * @param  list<string>  $permissions
     * @return array{token: PersonalAccessToken, plain: string}
     *
     * @throws ValidationException
     */
    public function create(User $user, string $name, array $permissions, int $days): array
    {
        $organisation = CurrentOrganisation::id();
        $name = trim($name);

        if ($organisation === null || ! $this->access->can($user, Permission::IntegrationsTokens)) {
            throw ValidationException::withMessages(['name' => 'You cannot make API tokens here.']);
        }

        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Give the token a name of up to 80 characters, so you can recognise it later.']);
        }

        if ($days < 1 || $days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['days' => 'A token lasts between 1 and '.self::MAX_DAYS.' days.']);
        }

        $allowed = array_map(fn (Permission $p) => $p->value, ApiResources::TOKEN_PERMISSIONS);
        $permissions = array_values(array_unique($permissions));

        if ($permissions === []) {
            throw ValidationException::withMessages(['permissions' => 'Choose at least one thing the token may do.']);
        }

        foreach ($permissions as $value) {
            $permission = Permission::tryFrom($value);

            if (! in_array($value, $allowed, true) || $permission === null || ! $this->access->can($user, $permission)) {
                throw ValidationException::withMessages(['permissions' => 'A token can only do what you may do yourself, and only what the API offers.']);
            }
        }

        if ($this->live($user)->count() >= self::MAX_LIVE) {
            throw ValidationException::withMessages(['name' => 'You already have '.self::MAX_LIVE.' tokens. Revoke one you no longer use first.']);
        }

        $new = $user->createToken($name, $permissions, now()->addDays($days));
        $model = $new->accessToken;
        assert($model instanceof PersonalAccessToken);
        $model->forceFill(['organisation_id' => $organisation])->save();

        $this->audit->record('api.token.created', ['subject_type' => 'api_token', 'subject_id' => (int) $model->getKey(), 'after' => ['name' => $name, 'permissions' => $permissions, 'expires_in_days' => $days]]);

        return ['token' => $model, 'plain' => $new->plainTextToken];
    }

    /** Revoke a token: its owner may always; someone who manages integrations may revoke anyone's in the organisation. */
    public function revoke(User $actor, PersonalAccessToken $token): void
    {
        $organisation = CurrentOrganisation::id();

        abort_unless($organisation !== null && (int) $token->organisation_id === $organisation, 404);
        abort_unless($token->tokenable_id === $actor->getKey() || $this->access->can($actor, Permission::IntegrationsManage), 403);

        $name = $token->name;
        $id = (int) $token->getKey();
        $token->delete();

        $this->audit->record('api.token.revoked', ['subject_type' => 'api_token', 'subject_id' => $id, 'after' => ['name' => $name]]);
    }

    /** @return EloquentCollection<int, PersonalAccessToken> the live tokens of one person in this organisation */
    public function live(User $user): EloquentCollection
    {
        return PersonalAccessToken::query()->where('organisation_id', CurrentOrganisation::id())->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->getKey())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('id')->get();
    }

    /** @return EloquentCollection<int, PersonalAccessToken> every live token in this organisation */
    public function everyone(): EloquentCollection
    {
        return PersonalAccessToken::query()->where('organisation_id', CurrentOrganisation::id())->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('id')->get();
    }
}
