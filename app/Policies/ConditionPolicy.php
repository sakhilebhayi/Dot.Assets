<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\ConditionAssessment;
use App\Models\User;
use App\Services\Access\AccessResolver;

/** Seeing assessments is for anyone who may see conditions; recording one is for the asset in hand; the scale and the intervals are the whole organisation's. */
class ConditionPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::ConditionsView);
    }

    public function view(User $user, ConditionAssessment $assessment): bool
    {
        $asset = Asset::query()->whereKey($assessment->asset_id)->first();

        return $asset !== null && $this->access->canOn($user, Permission::ConditionsView, $asset);
    }

    public function create(User $user, Asset $asset): bool
    {
        return $this->access->canOn($user, Permission::ConditionsAssess, $asset);
    }

    public function configure(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ConditionsConfigure);
    }
}
