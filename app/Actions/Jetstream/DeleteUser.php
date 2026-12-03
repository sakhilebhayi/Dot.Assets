<?php

namespace App\Actions\Jetstream;

use App\Models\User;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * "Delete my account". For now the platform holds no register records, so Jetstream's own behaviour applies: the person's teams, tokens and profile go, then the
 * person. EA rule for P1: as soon as audit and register rows point at users, this becomes anonymisation (the audit trail never loses who did what), and the
 * foreign keys from those rows to users are RESTRICT so any other delete path fails loudly.
 */
class DeleteUser implements DeletesUsers
{
    public function __construct(protected DeletesTeams $deletesTeams) {}

    public function delete(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function ($team) {
            $this->deletesTeams->delete($team);
        });

        $user->deleteProfilePhoto();
        $user->tokens->each->delete();
        $user->delete();
    }
}
