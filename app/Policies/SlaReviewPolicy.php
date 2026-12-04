<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SlaReview;
use App\Models\User;
use App\Services\Access\AccessResolver;

class SlaReviewPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::ReviewsView);
    }

    public function view(User $user, SlaReview $review): bool
    {
        return $this->access->can($user, Permission::ReviewsView);
    }

    public function generate(User $user): bool
    {
        return $this->access->can($user, Permission::ReviewsGenerate);
    }

    public function signoff(User $user): bool
    {
        return $this->access->can($user, Permission::ReviewsSignoff);
    }
}
