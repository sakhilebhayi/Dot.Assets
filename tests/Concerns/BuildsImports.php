<?php

namespace Tests\Concerns;

use App\Enums\ImportKind;
use App\Enums\Role;
use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\Location;
use App\Models\RoleAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Import\ImportRunner;
use App\Support\CurrentOrganisation;
use Illuminate\Http\UploadedFile;

/** A company with an uploader, an approver and the small structure the fixture files refer to, and a few steps of the import flow done through the real runner. */
trait BuildsImports
{
    use BuildsRegister;

    protected Team $team;

    protected User $uploader;

    protected User $approver;

    protected User $admin;

    protected function setUpImports(): void
    {
        [$this->team, $owner] = $this->company();
        $this->uploader = $this->member($this->team, Role::AssetManager);
        $this->approver = $this->member($this->team, Role::FinanceManager);
        // The company already has people with roles, so the first-visit grant to the owner would not fire: give the owner the role directly.
        CurrentOrganisation::run($this->team->id, fn () => RoleAssignment::query()->create(['user_id' => $owner->id, 'role' => Role::SystemAdministrator]));
        app(AccessResolver::class)->flush();
        $this->admin = $owner->fresh();

        CurrentOrganisation::run($this->team->id, function (): void {
            $fin = Department::query()->create(['code' => 'FIN', 'name' => 'Finance']);
            $ops = Department::query()->create(['code' => 'OPS', 'name' => 'Operations']);
            CostCentre::query()->create(['code' => 'CC1', 'name' => 'Head office', 'department_id' => $fin->id]);
            CostCentre::query()->create(['code' => 'CC2', 'name' => 'Operations centre', 'department_id' => $ops->id]);
            Location::query()->create(['code' => 'HQ', 'name' => 'Head office', 'depth' => 0]);
            Location::query()->create(['code' => 'HQ-2F', 'name' => 'Second floor', 'depth' => 0]);
            AssetCategory::query()->create(['code' => 'IT', 'name' => 'IT equipment']);
            AssetCategory::query()->create(['code' => 'FUR', 'name' => 'Furniture']);
            Custodian::query()->create(['name' => 'Pat Custodian', 'employee_number' => 'E1001', 'department_id' => $fin->id]);
            Custodian::query()->create(['name' => 'Sam Keeper', 'employee_number' => 'E1002', 'department_id' => $ops->id]);
        });
    }

    protected function tearDownImports(): void
    {
        $this->tearDownRegister();
    }

    /** @return array<string, string> the mapping for tests/fixtures/imports/assets-valid.csv */
    protected function validMapping(): array
    {
        return [
            'asset_number' => 'Asset number', 'description' => 'Description', 'serial_number' => 'Serial number', 'category' => 'Category', 'department' => 'Department',
            'cost_centre' => 'Cost centre', 'location' => 'Location', 'custodian' => 'Custodian', 'acquisition_date' => 'Acquisition date',
            'acquisition_cost' => 'Acquisition cost', 'current_value' => 'Current value', 'condition' => 'Condition',
        ];
    }

    protected function fixture(string $name): string
    {
        return base_path('tests/fixtures/imports/'.$name);
    }

    protected function csvFile(string $content, string $name = 'upload.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    protected function uploadedFixture(string $name): UploadedFile
    {
        return new UploadedFile($this->fixture($name), $name, 'text/csv', null, true);
    }

    /**
     * Upload, map and check a file as the uploader.
     *
     * @param  array<string, string>  $mapping
     * @param  array<string, mixed>  $options
     */
    protected function checked(UploadedFile $file, ImportKind $kind, array $mapping, array $options = []): ImportBatch
    {
        return CurrentOrganisation::run($this->team->id, function () use ($file, $kind, $mapping, $options): ImportBatch {
            $runner = app(ImportRunner::class);
            $batch = $runner->upload($this->uploader, $file, $kind);
            $batch = $runner->saveMapping($this->uploader, $batch, $mapping, $options);
            $runner->validate($batch);

            return $batch->refresh();
        });
    }

    /** Check, submit and approve a file; the import runs at once (the queue is sync in tests). */
    protected function imported(UploadedFile $file, ImportKind $kind, array $mapping, array $options = []): ImportBatch
    {
        $batch = $this->checked($file, $kind, $mapping, $options);

        return CurrentOrganisation::run($this->team->id, function () use ($batch): ImportBatch {
            $runner = app(ImportRunner::class);
            $runner->submit($this->uploader, $batch);
            $runner->decide($this->approver, $batch->refresh(), true);

            return $batch->refresh();
        });
    }
}
