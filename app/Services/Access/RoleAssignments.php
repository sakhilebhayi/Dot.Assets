<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\CostCentre;
use App\Models\Department;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\BusinessTurn;
use App\Support\CurrentOrganisation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Gives and takes away roles. Every change is audited (permission changes are on the spec's list of things the trail must hold). */
class RoleAssignments
{
    public function __construct(private readonly AuditLog $audit, private readonly AccessResolver $access) {}

    public function assign(User $actor, User $person, Role $role, ?int $departmentId = null, ?int $costCentreId = null, string $source = 'web'): RoleAssignment
    {
        $team = $this->team();

        // EA review F1: only someone whose own System Administrator role covers the whole company may give a role; a narrowed one cannot widen themselves.
        if ($source === 'web' && ! $this->access->canAcrossOrganisation($actor, Permission::AccessManage)) {
            throw new AuthorizationException('Only a role that covers the whole company can give roles.');
        }

        if (! $team->hasUser($person) && $team->user_id !== $person->getKey()) {
            throw ValidationException::withMessages(['user_id' => 'That person is not part of this company in InfoDot. Add them there first.']);
        }

        if ($role->scopeKind() === 'department' && $departmentId === null) {
            throw ValidationException::withMessages(['department_id' => 'This role works inside one department. Choose it.']);
        }

        if ($role->scopeKind() === 'cost_centre' && $costCentreId === null) {
            throw ValidationException::withMessages(['cost_centre_id' => 'This role works inside one cost centre. Choose it.']);
        }

        if ($departmentId !== null && ! Department::query()->active()->whereKey($departmentId)->exists()) {
            throw ValidationException::withMessages(['department_id' => 'That department does not exist here.']);
        }

        if ($costCentreId !== null && ! CostCentre::query()->active()->whereKey($costCentreId)->exists()) {
            throw ValidationException::withMessages(['cost_centre_id' => 'That cost centre does not exist here.']);
        }

        return DB::transaction(function () use ($actor, $person, $role, $departmentId, $costCentreId, $source): RoleAssignment {
            $duplicate = RoleAssignment::query()->where('user_id', $person->getKey())->where('role', $role->value)
                ->where('department_id', $departmentId)->where('cost_centre_id', $costCentreId)->exists();

            if ($duplicate) {
                throw ValidationException::withMessages(['role' => 'They already hold this role with the same scope.']);
            }

            $assignment = RoleAssignment::query()->create([
                'user_id' => $person->getKey(), 'role' => $role, 'department_id' => $departmentId, 'cost_centre_id' => $costCentreId, 'assigned_by' => $actor->getKey(),
            ]);

            $this->audit->record('access.assigned', [
                'subject' => $assignment, 'actor' => $actor, 'source' => $source,
                'after' => ['user_id' => $person->getKey(), 'role' => $role->value, 'department_id' => $departmentId, 'cost_centre_id' => $costCentreId],
            ]);

            $this->access->flush();

            return $assignment;
        });
    }

    public function revoke(User $actor, RoleAssignment $assignment, string $source = 'web'): void
    {
        if ($source === 'web' && ! $this->access->canAcrossOrganisation($actor, Permission::AccessManage)) {
            throw new AuthorizationException('Only a role that covers the whole company can take roles away.');
        }

        BusinessTurn::fresh($assignment, function () use ($actor, $assignment, $source): void {
            if ($assignment->role === Role::SystemAdministrator
                && RoleAssignment::query()->where('role', Role::SystemAdministrator->value)->where('id', '!=', $assignment->getKey())->doesntExist()) {
                throw ValidationException::withMessages(['role' => 'This is the last System Administrator. Give the role to someone else first, or nobody could manage access.']);
            }

            $before = ['user_id' => $assignment->user_id, 'role' => $assignment->role->value, 'department_id' => $assignment->department_id, 'cost_centre_id' => $assignment->cost_centre_id];

            $this->audit->record('access.revoked', ['subject' => $assignment, 'actor' => $actor, 'source' => $source, 'before' => $before]);
            $assignment->delete();
            $this->access->flush();
        });
    }

    private function team(): Team
    {
        $id = CurrentOrganisation::id();

        return Team::query()->findOrFail($id);
    }
}
