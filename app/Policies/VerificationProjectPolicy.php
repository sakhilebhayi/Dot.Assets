<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\VerificationStatus;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Services\Access\AccessResolver;

/**
 * Verification works on whole projects, so managing, reviewing and reporting need the permission for the whole organisation. A verifier sees, and may scan in,
 * only the projects they are assigned to, and only while the project is running. Whether the person reviewing took part is the ApprovalGuard's rule where the decision is made.
 */
class VerificationProjectPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::VerificationView);
    }

    public function view(User $user, VerificationProject $project): bool
    {
        if (! $this->access->can($user, Permission::VerificationView)) {
            return false;
        }

        return $this->seesAll($user) || $this->assigned($user, $project);
    }

    public function create(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::VerificationManage);
    }

    public function update(User $user, VerificationProject $project): bool
    {
        return $this->create($user);
    }

    public function perform(User $user, VerificationProject $project): bool
    {
        return $this->access->can($user, Permission::VerificationPerform) && $project->status === VerificationStatus::Active && $this->assigned($user, $project);
    }

    public function review(User $user, VerificationProject $project): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::VerificationReview);
    }

    public function report(User $user, VerificationProject $project): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::VerificationReport) || $this->review($user, $project) || $this->create($user);
    }

    public function decide(User $user, VerificationDiscrepancy $discrepancy): bool
    {
        return $this->review($user, $discrepancy->project);
    }

    public function seesAll(User $user): bool
    {
        foreach ([Permission::VerificationManage, Permission::VerificationReview, Permission::VerificationReport] as $permission) {
            if ($this->access->canAcrossOrganisation($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    private function assigned(User $user, VerificationProject $project): bool
    {
        return $project->verifiers()->where('users.id', $user->getKey())->exists();
    }
}
