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
use App\Support\CurrentOrganisation;

/** P5: a company with a requester, an approver, a finance approver, a receiver and an administrator, two places with a custodian each, and assets in service. */
trait BuildsLife
{
    use BuildsRegister;

    protected Team $team;

    protected User $admin;

    protected User $requester;

    protected User $approver;

    protected User $finance;

    protected User $receiver;

    protected User $auditor;

    /** @var array{department: Department, cost_centre: CostCentre, location: Location, category: AssetCategory, custodian: Custodian} */
    protected array $structure;

    /** @var array{department: Department, cost_centre: CostCentre, location: Location, custodian: Custodian} */
    protected array $other;

    protected function setUpLife(): void
    {
        [$this->team, $owner] = $this->company();
        CurrentOrganisation::run($this->team->id, fn () => RoleAssignment::query()->create(['user_id' => $owner->id, 'role' => Role::SystemAdministrator]));
        $this->requester = $this->member($this->team, Role::AssetManager);
        $this->approver = $this->member($this->team, Role::AssetManager);
        $this->finance = $this->member($this->team, Role::FinanceManager);
        $this->receiver = $this->member($this->team, Role::AssetManager);
        $this->auditor = $this->member($this->team, Role::Auditor);
        app(AccessResolver::class)->flush();
        $this->admin = $owner->fresh();
        $this->structure = $this->structure($this->team);
        $this->other = CurrentOrganisation::run($this->team->id, function () {
            $department = Department::query()->create(['code' => 'OPS', 'name' => 'Operations']);

            return [
                'department' => $department,
                'cost_centre' => CostCentre::query()->create(['code' => 'CC2', 'name' => 'Depot', 'department_id' => $department->id]),
                'location' => Location::query()->create(['code' => 'DEP', 'name' => 'Depot', 'depth' => 0]),
                'custodian' => Custodian::query()->create(['name' => 'Dana Depot', 'department_id' => $department->id]),
            ];
        });
    }

    protected function tearDownLife(): void
    {
        $this->tearDownRegister();
    }

    /**
     * An approved asset that is in service at the first place.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function inService(array $overrides = []): Asset
    {
        static $n = 0;
        $n++;

        return $this->approvedAsset($this->team, $this->requester, $this->approver, $overrides + [
            'description' => "Projector {$n}", 'barcode' => 'BC'.$this->team->id.'-'.$n, 'lifecycle' => 'in_service', 'department_id' => $this->structure['department']->id,
            'cost_centre_id' => $this->structure['cost_centre']->id, 'location_id' => $this->structure['location']->id, 'custodian_id' => $this->structure['custodian']->id,
            'category_id' => $this->structure['category']->id,
        ]);
    }

    protected function in(callable $do): mixed
    {
        return CurrentOrganisation::run($this->team->id, $do);
    }
}
