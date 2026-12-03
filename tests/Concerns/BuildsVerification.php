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
use App\Models\VerificationProject;
use App\Services\Access\AccessResolver;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationSync;
use App\Support\CurrentOrganisation;
use Illuminate\Support\Str;

/** A company with a manager, two verifiers, a supervisor and an administrator, a small structure with ten assets, and helpers to run a project and send scans. */
trait BuildsVerification
{
    use BuildsRegister;

    protected Team $team;

    protected User $admin;

    protected User $manager;

    protected User $verifier;

    protected User $otherVerifier;

    protected User $supervisor;

    /** @var array{department: Department, cost_centre: CostCentre, location: Location, category: AssetCategory, custodian: Custodian} */
    protected array $structure;

    /** @var list<Asset> */
    protected array $assets = [];

    protected function setUpVerification(int $assets = 4): void
    {
        [$this->team, $owner] = $this->company();
        $this->manager = $this->member($this->team, Role::AssetManager);
        $this->verifier = $this->member($this->team, Role::VerificationOfficer);
        $this->otherVerifier = $this->member($this->team, Role::VerificationOfficer);
        $this->supervisor = $this->member($this->team, Role::AssetManager);
        CurrentOrganisation::run($this->team->id, fn () => RoleAssignment::query()->create(['user_id' => $owner->id, 'role' => Role::SystemAdministrator]));
        app(AccessResolver::class)->flush();
        $this->admin = $owner->fresh();
        $this->structure = $this->structure($this->team);

        $creator = $this->member($this->team, Role::AssetManager);
        $approver = $this->member($this->team, Role::AssetManager);

        for ($i = 1; $i <= $assets; $i++) {
            $this->assets[] = $this->approvedAsset($this->team, $creator, $approver, [
                'description' => "Laptop {$i}", 'barcode' => "6009000{$i}", 'department_id' => $this->structure['department']->id, 'cost_centre_id' => $this->structure['cost_centre']->id,
                'location_id' => $this->structure['location']->id, 'custodian_id' => $this->structure['custodian']->id, 'category_id' => $this->structure['category']->id,
            ]);
        }
    }

    protected function tearDownVerification(): void
    {
        $this->tearDownRegister();
    }

    /** @param  array<string, mixed>  $overrides */
    protected function project(array $overrides = [], bool $start = true, ?array $verifiers = null): VerificationProject
    {
        return CurrentOrganisation::run($this->team->id, function () use ($overrides, $start, $verifiers) {
            $projects = app(VerificationProjects::class);
            $project = $projects->create($this->manager, $overrides + ['name' => 'Year-end count', 'period_start' => now()->toDateString(), 'period_end' => now()->addDays(10)->toDateString()]);
            $projects->setVerifiers($this->manager, $project, $verifiers ?? [$this->verifier->id, $this->otherVerifier->id]);

            if ($start) {
                $projects->activate($this->manager, $project);
            }

            return $project->fresh();
        });
    }

    /**
     * One scan item as a device would send it.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function scan(VerificationProject $project, string $code, array $extra = []): array
    {
        return $extra + ['key' => Str::random(32), 'project_id' => $project->id, 'code' => $code, 'outcome' => 'present', 'verified_at' => now()->toIso8601String()];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function send(User $user, array $items, string $device = 'dev-test'): array
    {
        return CurrentOrganisation::run($this->team->id, fn () => app(VerificationSync::class)->submit($user, $device, $items));
    }
}
