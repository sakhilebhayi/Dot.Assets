<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;

/** Maintenance plans and work orders (P9): anyone with a role may see them, planners change them, and the people who do the work start and finish them. */
class MaintenancePolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::MaintenanceView);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user): bool
    {
        return $this->access->can($user, Permission::MaintenanceManage);
    }

    public function work(User $user, ?WorkOrder $order = null): bool
    {
        return $this->access->can($user, Permission::MaintenanceWork);
    }
}
