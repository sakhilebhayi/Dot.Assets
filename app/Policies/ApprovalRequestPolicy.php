<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;

class ApprovalRequestPolicy
{
    public function __construct(private readonly AccessResolver $access, private readonly ApprovalGuard $guard) {}

    /** Anyone can open the page; what it lists is filtered to their own requests and the ones they may decide or are allowed to see. */
    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::AssetsView) || $this->access->can($user, Permission::ApprovalsView);
    }

    public function view(User $user, ApprovalRequest $request): bool
    {
        return $request->proposed_by === $user->getKey()
            || ($this->access->can($user, Permission::ApprovalsView) && $request->asset !== null && $this->access->canOn($user, Permission::AssetsView, $request->asset));
    }

    public function decide(User $user, ApprovalRequest $request): bool
    {
        return $this->guard->canDecide($user, $request);
    }
}
