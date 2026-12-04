<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Release;
use App\Models\User;
use App\Services\Access\AccessResolver;

class ReleasePolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::ReleasesView);
    }

    public function view(User $user, Release $release): bool
    {
        return $this->access->can($user, Permission::ReleasesView);
    }

    public function manage(User $user): bool
    {
        return $this->access->can($user, Permission::ReleasesManage);
    }

    public function test(User $user): bool
    {
        return $this->access->can($user, Permission::ReleasesTest);
    }

    public function signoff(User $user): bool
    {
        return $this->access->can($user, Permission::ReleasesSignoff);
    }

    public function deploy(User $user): bool
    {
        return $this->access->can($user, Permission::ReleasesDeploy);
    }
}
