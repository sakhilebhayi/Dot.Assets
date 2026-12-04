<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\Disposal;
use App\Models\User;
use App\Services\Access\AccessResolver;

/**
 * A disposal is about one asset, so every check is the permission for that asset (inside the department and cost centre the person's role covers). Whether the
 * people deciding took part, or are the same person, is the ApprovalGuard's rule where each decision is made.
 */
class DisposalPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::DisposalsView);
    }

    public function view(User $user, Disposal $disposal): bool
    {
        return $this->on($user, Permission::DisposalsView, $disposal);
    }

    public function create(User $user, ?Asset $asset = null): bool
    {
        return $asset === null ? $this->access->can($user, Permission::DisposalsRequest) : $this->access->canOn($user, Permission::DisposalsRequest, $asset);
    }

    public function attach(User $user, Disposal $disposal): bool
    {
        return $this->on($user, Permission::DisposalsRequest, $disposal);
    }

    public function cancel(User $user, Disposal $disposal): bool
    {
        return $this->on($user, Permission::DisposalsRequest, $disposal) || $this->on($user, Permission::DisposalsApprove, $disposal);
    }

    public function decideAsset(User $user, Disposal $disposal): bool
    {
        return $this->on($user, Permission::DisposalsApprove, $disposal);
    }

    public function decideFinance(User $user, Disposal $disposal): bool
    {
        return $this->on($user, Permission::DisposalsApproveFinance, $disposal);
    }

    public function complete(User $user, Disposal $disposal): bool
    {
        return $this->on($user, Permission::DisposalsComplete, $disposal);
    }

    public function export(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::DisposalsExport);
    }

    private function on(User $user, Permission $permission, Disposal $disposal): bool
    {
        $asset = Asset::query()->whereKey($disposal->asset_id)->first();

        return $asset !== null && $this->access->canOn($user, $permission, $asset);
    }
}
