<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Support\Facades\DB;

/**
 * The first person into a company's register. When a company has nobody with a role yet, its owner in InfoDot becomes System Administrator (once, audited);
 * everyone else has no access until an administrator gives them a role (docs/ROLES.md). Idempotent and race-safe: the unique role row and the empty check
 * run in one transaction.
 */
class OrganisationBootstrap
{
    public function __construct(private readonly AuditLog $audit, private readonly AccessResolver $access) {}

    public function ensureOwnerIsAdministrator(User $user, Team $team): bool
    {
        if ($team->user_id !== $user->getKey()) {
            return false;
        }

        return CurrentOrganisation::run((int) $team->getKey(), function () use ($user, $team): bool {
            return DB::transaction(function () use ($user, $team): bool {
                if (RoleAssignment::query()->exists()) {
                    return false;
                }

                $assignment = RoleAssignment::query()->create(['user_id' => $user->getKey(), 'role' => Role::SystemAdministrator, 'assigned_by' => null]);

                $this->audit->record('access.bootstrapped', [
                    'organisation_id' => $team->getKey(), 'subject' => $assignment, 'actor' => $user,
                    'after' => ['user_id' => $user->getKey(), 'role' => Role::SystemAdministrator->value], 'reason' => 'First sign-in of the company owner',
                ]);

                $this->access->flush();

                return true;
            });
        });
    }
}
