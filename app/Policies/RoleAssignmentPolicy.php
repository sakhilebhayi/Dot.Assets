<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\Access\AccessResolver;

class RoleAssignmentPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::AccessView) || $this->access->can($user, Permission::AccessManage);
    }

    public function create(User $user): bool
    {
        return $this->access->can($user, Permission::AccessManage);
    }

    public function delete(User $user, RoleAssignment $assignment): bool
    {
        return $this->access->can($user, Permission::AccessManage);
    }
}
