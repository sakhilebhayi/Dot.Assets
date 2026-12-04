<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class TeamPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Team $team): bool
    {
        // The Jetstream team page only holds the member, invitation, rename and delete screens, all of which are closed here (membership comes from InfoDot).
        return false;
    }

    /**
     * Nobody makes a company here. A company exists because InfoDot says so (SyncTeamsFromInfoDot, with its uuid and its entitlement); a company
     * made on this side would hold the register with no licence behind it (EA round 2 F1).
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Companies and who belongs to them come from InfoDot (SyncTeamsFromInfoDot, the SSO provisioning), never from the Jetstream team screens: an owner who could
     * invite or remove people here would add a second source of membership next to InfoDot, and invite any address into the register (round 3 review F1).
     * Who may do what inside the register is the role list (/access), which only works on people already in the company.
     */
    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Team $team): bool
    {
        return false;
    }

    /**
     * Determine whether the user can add team members.
     */
    public function addTeamMember(User $user, Team $team): bool
    {
        return false;
    }

    /**
     * Determine whether the user can update team member permissions.
     */
    public function updateTeamMember(User $user, Team $team): bool
    {
        return false;
    }

    /**
     * Determine whether the user can remove team members.
     */
    public function removeTeamMember(User $user, Team $team): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Team $team): bool
    {
        return false;
    }
}
