<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Register\ApprovalWorkflow;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/** Companies, people with roles, and a small structure, for the register tests. */
trait BuildsRegister
{
    protected function tearDownRegister(): void
    {
        CurrentOrganisation::reset();
    }

    /** Take the append-only guard off a table, the way someone with database access could: SQLite has two triggers, PostgreSQL one. */
    protected function dropAppendOnlyGuard(string $table): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("DROP TRIGGER {$table}_no_change ON {$table}");

            return;
        }

        DB::unprepared("DROP TRIGGER {$table}_no_update");
        DB::unprepared("DROP TRIGGER {$table}_no_delete");

        if (DB::getDriverName() !== 'sqlite') {
            // MariaDB saves everything done so far when a rule is dropped, so the next test starts from new tables.
            RefreshDatabaseState::$migrated = false;
        }
    }

    /** @return array{0: Team, 1: User} a company and its InfoDot owner (no role yet) */
    protected function company(string $name = 'Acme Ltd'): array
    {
        $owner = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);
        $team = Team::query()->forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false]);
        $owner->switchTeam($team);

        return [$team, $owner->fresh()];
    }

    /** A signed-in member of the company with one role (given straight, bypassing the screens). */
    protected function member(Team $team, Role $role, ?int $departmentId = null, ?int $costCentreId = null): User
    {
        $user = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);
        $team->users()->attach($user, ['role' => 'editor']);
        $user->switchTeam($team);

        CurrentOrganisation::run($team->id, fn () => RoleAssignment::query()->create([
            'user_id' => $user->id, 'role' => $role, 'department_id' => $departmentId, 'cost_centre_id' => $costCentreId,
        ]));

        app(AccessResolver::class)->flush();

        return $user->fresh();
    }

    /**
     * @return array{department: Department, cost_centre: CostCentre, location: Location, category: AssetCategory, custodian: Custodian}
     */
    protected function structure(Team $team, string $suffix = ''): array
    {
        return CurrentOrganisation::run($team->id, function () use ($suffix) {
            $department = Department::query()->create(['code' => 'FIN'.$suffix, 'name' => 'Finance'.$suffix]);

            return [
                'department' => $department,
                'cost_centre' => CostCentre::query()->create(['code' => 'CC1'.$suffix, 'name' => 'Head office'.$suffix, 'department_id' => $department->id]),
                'location' => Location::query()->create(['code' => 'HQ'.$suffix, 'name' => 'Head office'.$suffix, 'depth' => 0]),
                'category' => AssetCategory::query()->create(['code' => 'IT'.$suffix, 'name' => 'IT equipment'.$suffix]),
                'custodian' => Custodian::query()->create(['name' => 'Pat Custodian'.$suffix, 'department_id' => $department->id]),
            ];
        });
    }

    /**
     * A registered, approved asset in the given organisation (made through the real service, then approved by a second person).
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function approvedAsset(Team $team, User $creator, User $approver, array $overrides = []): Asset
    {
        return CurrentOrganisation::run($team->id, function () use ($creator, $approver, $overrides) {
            $asset = app(AssetChanges::class)->create($creator, array_merge(['description' => 'Laptop', 'acquisition_cost_cents' => 1500000, 'current_value_cents' => 1200000], $overrides));
            $request = $asset->approvals()->firstOrFail();
            app(ApprovalWorkflow::class)->decide($approver, $request, true);

            return $asset->fresh();
        });
    }
}
