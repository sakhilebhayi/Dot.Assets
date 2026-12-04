<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

/**
 * Who may do what, and to which assets. Roles are given per person per organisation (role_assignments); a role's permissions are code (Role::permissions());
 * an assignment may be narrowed to one department or cost centre, and the department and cost-centre manager roles always are. A person with no assignment
 * in the current organisation can do nothing in it, and a person with no current organisation (a personal workspace) can do nothing at all.
 *
 * Memoised per request and organisation; RoleAssignments flushes it whenever a role changes.
 */
class AccessResolver
{
    /** @var array<string, Collection<int, RoleAssignment>> */
    private array $memo = [];

    /** @return Collection<int, RoleAssignment> */
    public function assignments(User $user): Collection
    {
        $organisation = CurrentOrganisation::id();

        if ($organisation === null) {
            return new Collection;
        }

        return $this->memo[$organisation.':'.$user->getKey()] ??= RoleAssignment::query()->where('user_id', $user->getKey())->get();
    }

    public function flush(): void
    {
        $this->memo = [];
    }

    /** Does any role this person holds here grant the permission (anywhere in the organisation)? A company-wide door (Permission::isOrganisationWide) needs an unrestricted role. */
    public function can(User $user, Permission $permission): bool
    {
        if ($permission->isOrganisationWide()) {
            return $this->canAcrossOrganisation($user, $permission);
        }

        return $this->granting($user, $permission)->isNotEmpty();
    }

    /**
     * Does a role they hold grant it for the WHOLE organisation (not narrowed to a department or cost centre)? Imports and the data-quality checks work
     * on the whole register, so a person confined to one department cannot run them.
     */
    public function canAcrossOrganisation(User $user, Permission $permission): bool
    {
        return $this->granting($user, $permission)->contains(fn (RoleAssignment $a) => $this->isUnrestricted($a));
    }

    /** Does a role they hold grant it for THIS asset (inside the department and cost centre the role covers)? */
    public function canOn(User $user, Permission $permission, Asset $asset): bool
    {
        return $this->granting($user, $permission)->contains(fn (RoleAssignment $a) => $this->covers($a, $asset->department_id, $asset->cost_centre_id));
    }

    /**
     * Narrow an asset query to what the person may see: nothing without assets.view, everything the organisation holds for an unrestricted role,
     * otherwise only the assets inside the departments and cost centres their roles cover.
     *
     * @param  Builder<Asset>  $query
     * @return Builder<Asset>
     */
    public function limitAssets(Builder $query, User $user, Permission $permission = Permission::AssetsView): Builder
    {
        $granting = $this->granting($user, $permission);

        if ($granting->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        if ($granting->contains(fn (RoleAssignment $a) => $this->isUnrestricted($a))) {
            return $query;
        }

        return $query->where(function (Builder $outer) use ($granting): void {
            foreach ($granting as $assignment) {
                $outer->orWhere(function (Builder $one) use ($assignment): void {
                    // A narrowed role with neither a department nor a cost centre covers nothing (round 4: the empty closure used to add no WHERE and covered everything).
                    if ($assignment->department_id === null && $assignment->cost_centre_id === null) {
                        $one->whereRaw('1 = 0');

                        return;
                    }

                    if ($assignment->department_id !== null) {
                        $one->where('assets.department_id', $assignment->department_id);
                    }

                    if ($assignment->cost_centre_id !== null) {
                        $one->where('assets.cost_centre_id', $assignment->cost_centre_id);
                    }
                });
            }
        });
    }

    /**
     * Narrow a query of records that are about assets (support calls, change requests) to what the person may see. An unrestricted role sees them all;
     * a role narrowed to a department or cost centre sees only a record whose linked assets all sit inside what it covers (a record with no linked
     * asset is not "inside" anything, so it is theirs only through their own authorship, which the caller adds).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function limitLinkedRecords(Builder $query, User $user, Permission $permission, string $pivotTable, string $foreignKey): Builder
    {
        $granting = $this->granting($user, $permission);

        if ($granting->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        if ($granting->contains(fn (RoleAssignment $a) => $this->isUnrestricted($a))) {
            return $query;
        }

        $table = $query->getModel()->getTable();
        $inside = $this->limitAssets(Asset::query(), $user, $permission)->select('assets.id');

        return $query
            ->whereIn($table.'.id', fn ($q) => $q->select($foreignKey)->from($pivotTable)->whereIn('asset_id', (clone $inside)->toBase()))
            ->whereNotIn($table.'.id', fn ($q) => $q->select($foreignKey)->from($pivotTable)->whereNotIn('asset_id', (clone $inside)->toBase()));
    }

    /**
     * The same rule for one record: every asset it is about is inside what the person's role covers, and there is at least one.
     *
     * @param  BelongsToMany<Asset, *, *, *>  $assets
     */
    public function coversLinkedAssets(User $user, Permission $permission, BelongsToMany $assets): bool
    {
        if ($this->canAcrossOrganisation($user, $permission)) {
            return true;
        }

        $linked = $assets->get(['assets.id', 'assets.department_id', 'assets.cost_centre_id']);

        return $linked->isNotEmpty() && $linked->every(fn (Asset $asset) => $this->canOn($user, $permission, $asset));
    }

    /**
     * Narrow a query of records that point straight at one asset (a work order, a maintenance plan) to what the person's role covers. A row with no asset
     * (a plan for a whole category) is company-wide, so only a role that covers the whole company sees it. The one rule every such record uses (round 3 review).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function limitByAssetColumn(Builder $query, User $user, Permission $permission, string $column = 'asset_id'): Builder
    {
        $granting = $this->granting($user, $permission);

        if ($granting->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        if ($granting->contains(fn (RoleAssignment $a) => $this->isUnrestricted($a))) {
            return $query;
        }

        $table = $query->getModel()->getTable();

        return $query->whereIn($table.'.'.$column, $this->limitAssets(Asset::query(), $user, $permission)->select('assets.id'));
    }

    /** The same rule for one record: the asset it is about is inside what the role covers; no asset means company-wide. */
    public function coversAsset(User $user, Permission $permission, ?Asset $asset): bool
    {
        return $asset === null ? $this->canAcrossOrganisation($user, $permission) : $this->canOn($user, $permission, $asset);
    }

    /** Does a role they hold let them CREATE in this department / cost centre? Null means "no department named", which only an unrestricted role may do. */
    public function canCreateIn(User $user, Permission $permission, ?int $departmentId, ?int $costCentreId): bool
    {
        return $this->granting($user, $permission)->contains(function (RoleAssignment $a) use ($departmentId, $costCentreId): bool {
            return $this->isUnrestricted($a) || (($a->department_id !== null || $a->cost_centre_id !== null) && $this->covers($a, $departmentId, $costCentreId));
        });
    }

    /** @return Collection<int, RoleAssignment> */
    private function granting(User $user, Permission $permission): Collection
    {
        return $this->assignments($user)->filter(fn (RoleAssignment $a) => $a->role->grants($permission))->values();
    }

    private function isUnrestricted(RoleAssignment $a): bool
    {
        return $a->department_id === null && $a->cost_centre_id === null && $a->role->scopeKind() === 'organisation';
    }

    private function covers(RoleAssignment $a, ?int $departmentId, ?int $costCentreId): bool
    {
        if ($a->department_id !== null && $a->department_id !== $departmentId) {
            return false;
        }

        if ($a->cost_centre_id !== null && $a->cost_centre_id !== $costCentreId) {
            return false;
        }

        // A department or cost-centre role with no scope set cannot happen (RoleAssignments refuses it); if it ever did, it covers nothing.
        return $a->role->scopeKind() === 'organisation' || $a->department_id !== null || $a->cost_centre_id !== null;
    }
}
