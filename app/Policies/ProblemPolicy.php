<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Problem;
use App\Models\User;
use App\Services\Access\AccessResolver;

class ProblemPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::ProblemsView);
    }

    public function view(User $user, Problem $problem): bool
    {
        return $this->access->can($user, Permission::ProblemsView);
    }

    public function manage(User $user, ?Problem $problem = null): bool
    {
        return $this->access->can($user, Permission::ProblemsManage);
    }
}
