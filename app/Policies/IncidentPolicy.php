<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Incident;
use App\Models\User;
use App\Services\Access\AccessResolver;

/** Major incidents are seen by everyone who can see support calls and run by the support roles. */
class IncidentPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::SupportView);
    }

    public function view(User $user, Incident $incident): bool
    {
        return $this->access->can($user, Permission::SupportView);
    }

    public function manage(User $user, ?Incident $incident = null): bool
    {
        return $this->access->can($user, Permission::IncidentsManage);
    }
}
