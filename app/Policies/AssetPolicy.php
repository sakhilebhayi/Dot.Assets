<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\User;
use App\Services\Access\AccessResolver;

class AssetPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::AssetsView);
    }

    public function view(User $user, Asset $asset): bool
    {
        return $this->access->canOn($user, Permission::AssetsView, $asset);
    }

    public function create(User $user): bool
    {
        return $this->access->can($user, Permission::AssetsCreate);
    }

    public function update(User $user, Asset $asset): bool
    {
        return $this->access->canOn($user, Permission::AssetsUpdate, $asset);
    }

    public function transition(User $user, Asset $asset): bool
    {
        return $this->access->canOn($user, Permission::AssetsTransition, $asset);
    }

    public function archive(User $user, Asset $asset): bool
    {
        return $this->access->canOn($user, Permission::AssetsArchive, $asset);
    }

    public function export(User $user): bool
    {
        return $this->access->can($user, Permission::AssetsExport);
    }
}
