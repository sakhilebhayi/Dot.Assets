<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\ChangeType;
use App\Enums\Role;
use App\Models\ChangePolicy;
use App\Models\GovernanceSetting;
use App\Support\CurrentOrganisation;

/**
 * What an organisation starts with, made the first time governance needs it: the weekly capacity (40 hours), the user-test pass rate (95%), the worst open
 * defect that blocks a release (severity 2, "high") and who approves each type of change. A standard change is pre-approved, a normal one needs two
 * different people, an emergency one needs one. All of it is data the administrator edits; nothing here is read again once the rows exist.
 */
class GovernanceDefaults
{
    /** @return array<string, list<string>> the roles asked to approve, by change type */
    public static function approverRoles(): array
    {
        return [
            ChangeType::Standard->value => [],
            ChangeType::Normal->value => [Role::AssetManager->value, Role::FinanceManager->value, Role::CostCentreManager->value, Role::Executive->value],
            ChangeType::Emergency->value => [Role::AssetManager->value, Role::Executive->value],
        ];
    }

    public function ensure(): void
    {
        if (CurrentOrganisation::id() === null) {
            return;
        }

        if (! GovernanceSetting::query()->exists()) {
            GovernanceSetting::query()->create([]);
        }

        if (ChangePolicy::query()->count() >= count(ChangeType::cases())) {
            return;
        }

        foreach (ChangeType::cases() as $type) {
            ChangePolicy::query()->firstOrCreate(['type' => $type->value], ['approvals_required' => $type->defaultApprovals(), 'approver_roles' => self::approverRoles()[$type->value]]);
        }
    }

    public function settings(): GovernanceSetting
    {
        $this->ensure();

        return GovernanceSetting::query()->firstOrFail();
    }

    public function policy(ChangeType $type): ChangePolicy
    {
        $this->ensure();

        return ChangePolicy::query()->where('type', $type->value)->firstOrFail();
    }
}
