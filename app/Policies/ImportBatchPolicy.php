<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ImportStatus;
use App\Enums\Permission;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Access\AccessResolver;

/**
 * Imports work on the whole register, so every ability needs the permission for the WHOLE organisation: a role narrowed to one department cannot upload,
 * approve or roll back. Whether the approver is a different person is ApprovalGuard's rule, enforced where the decision is made.
 */
class ImportBatchPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ImportsView);
    }

    public function view(User $user, ImportBatch $batch): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ImportsUpload);
    }

    public function update(User $user, ImportBatch $batch): bool
    {
        return $this->create($user);
    }

    public function decide(User $user, ImportBatch $batch): bool
    {
        return $batch->status === ImportStatus::AwaitingApproval && $batch->uploaded_by !== $user->getKey() && $this->access->canAcrossOrganisation($user, Permission::ImportsApprove);
    }

    public function rollback(User $user, ImportBatch $batch): bool
    {
        return $batch->status === ImportStatus::Applied && $this->access->canAcrossOrganisation($user, Permission::ImportsRollback);
    }

    public function viewQuality(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::QualityView);
    }
}
