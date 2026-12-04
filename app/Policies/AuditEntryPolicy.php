<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Access\AccessResolver;

class AuditEntryPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::AuditView);
    }

    public function export(User $user): bool
    {
        return $this->access->can($user, Permission::AuditExport);
    }

    public function verify(User $user): bool
    {
        return $this->access->can($user, Permission::AuditVerify);
    }
}
