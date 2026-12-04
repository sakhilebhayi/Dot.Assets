<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Jetstream\Contracts\DeletesTeams;

/**
 * Account deletion = anonymisation. What identifies the person goes (name, address, password, photo, tokens, two-factor, InfoDot link, sessions, roles,
 * memberships and the personal workspace); what they DID stays, attached to the same user row, which now reads "Former user". The audit trail is never
 * edited: it stores the user id, and the name beside it is read from this row, so it is anonymised here and nowhere else. Companies the person owns are left
 * alone (they belong to InfoDot's company, not to the person); a person who is the last System Administrator of a register cannot leave until someone else is.
 */
class AnonymiseUser
{
    public const FORMER_NAME = 'Former user';

    public const PLACEHOLDER_DOMAIN = 'deleted.invalid';

    public function __construct(private readonly DeletesTeams $deletesTeams, private readonly AuditLog $audit, private readonly AccessResolver $access) {}

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());

            $organisations = DB::table('role_assignments')->where('user_id', $locked->getKey())->distinct()->pluck('organisation_id');

            foreach ($organisations as $organisation) {
                CurrentOrganisation::run((int) $organisation, function () use ($locked): void {
                    foreach (RoleAssignment::query()->where('user_id', $locked->getKey())->get() as $assignment) {
                        app(RoleAssignments::class)->revoke($locked, $assignment, 'account-deletion');
                    }
                });
            }

            $this->audit->record('user.anonymised', ['organisation_id' => null, 'actor' => $locked, 'subject_type' => 'user', 'subject_id' => $locked->getKey(), 'source' => 'account-deletion']);

            $locked->teams()->detach();
            /** @var Collection<int, Team> $personal */
            $personal = $locked->ownedTeams()->where('personal_team', true)->get();

            foreach ($personal as $team) {
                $this->deletesTeams->delete($team);
            }

            $locked->deleteProfilePhoto();
            $locked->tokens()->delete();

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $locked->getKey())->delete();
            }

            if (Schema::hasTable('dotsso_claims')) {
                DB::table('dotsso_claims')->where('user_key', (string) $locked->getKey())->delete();
            }

            $locked->forceFill([
                'name' => self::FORMER_NAME,
                'email' => 'former-user-'.$locked->getKey().'-'.Str::lower((string) Str::ulid()).'@'.self::PLACEHOLDER_DOMAIN,
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'profile_photo_path' => null,
                'current_team_id' => null,
                'infodot_user_uuid' => null,
                'infodot_signed_in_at' => null,
            ])->save();

            $this->access->flush();
        });
    }
}
