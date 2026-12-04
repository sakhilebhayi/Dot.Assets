<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\MaintenancePlan;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;

/**
 * Maintenance plans and work orders (P9). Anyone with a role may open the area, but a work order or a plan is about an asset, so a role narrowed to a department
 * or cost centre sees, raises and works only the ones about assets it covers (round 3 review F1); a plan for a whole category is company-wide. Planners change them,
 * and the people who do the work start and finish them.
 */
class MaintenancePolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::MaintenanceView);
    }

    public function view(User $user, ?WorkOrder $order = null): bool
    {
        return $this->viewAny($user) && ($order === null || $this->access->coversAsset($user, Permission::MaintenanceView, $order->asset));
    }

    /** With no record: may they plan and raise at all. With a record: is it about an asset they cover. */
    public function manage(User $user, WorkOrder|MaintenancePlan|null $record = null): bool
    {
        return $this->access->can($user, Permission::MaintenanceManage) && ($record === null || $this->access->coversAsset($user, Permission::MaintenanceManage, $record->asset));
    }

    public function work(User $user, ?WorkOrder $order = null): bool
    {
        return $this->access->can($user, Permission::MaintenanceWork) && ($order === null || $this->access->coversAsset($user, Permission::MaintenanceWork, $order->asset));
    }
}
