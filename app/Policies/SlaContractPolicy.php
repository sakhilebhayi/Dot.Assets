<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SlaContract;
use App\Models\User;
use App\Services\Access\AccessResolver;

class SlaContractPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::ContractsView);
    }

    public function view(User $user, SlaContract $contract): bool
    {
        return $this->access->can($user, Permission::ContractsView);
    }

    public function manage(User $user): bool
    {
        return $this->access->can($user, Permission::ContractsManage);
    }
}
