<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Access\AccessResolver;
use Illuminate\Database\Eloquent\Model;

/** One policy for the five pieces of structure (department, cost centre, location, category, custodian): everyone who can see the register reads them, administrators and asset managers change them. */
class StructurePolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::StructureView);
    }

    public function view(User $user, Model $model): bool
    {
        return $this->access->can($user, Permission::StructureView);
    }

    public function create(User $user): bool
    {
        return $this->access->can($user, Permission::StructureManage);
    }

    public function update(User $user, Model $model): bool
    {
        return $this->access->can($user, Permission::StructureManage);
    }

    public function archive(User $user, Model $model): bool
    {
        return $this->access->can($user, Permission::StructureManage);
    }
}
