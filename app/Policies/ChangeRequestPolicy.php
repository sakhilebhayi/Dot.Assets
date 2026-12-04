<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ChangeRequest;
use App\Models\User;
use App\Services\Access\AccessResolver;

class ChangeRequestPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::ChangesView);
    }

    public function view(User $user, ChangeRequest $change): bool
    {
        return $this->access->can($user, Permission::ChangesView)
            && ($change->requester_id === $user->getKey() || $this->access->coversLinkedAssets($user, Permission::ChangesView, $change->assets()));
    }

    public function create(User $user): bool
    {
        return $this->access->can($user, Permission::ChangesRequest);
    }

    public function author(User $user, ChangeRequest $change): bool
    {
        return ($change->requester_id === $user->getKey() && $this->access->can($user, Permission::ChangesRequest)) || $this->access->can($user, Permission::ChangesConfigure);
    }

    public function decide(User $user, ChangeRequest $change): bool
    {
        return $this->access->can($user, Permission::ChangesApprove) && $this->access->coversLinkedAssets($user, Permission::ChangesApprove, $change->assets());
    }

    public function implement(User $user, ChangeRequest $change): bool
    {
        return $this->access->can($user, Permission::ChangesImplement) && $this->access->coversLinkedAssets($user, Permission::ChangesImplement, $change->assets());
    }

    public function configure(User $user): bool
    {
        return $this->access->can($user, Permission::ChangesConfigure);
    }
}
