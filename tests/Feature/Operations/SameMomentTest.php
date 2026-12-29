<?php

namespace Tests\Feature\Operations;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\ImportBatch;
use App\Models\MaintenancePlan;
use App\Models\ReconciliationRun;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Models\WorkOrder;
use App\Services\Access\ApprovalRefused;
use App\Services\Access\RoleAssignments;
use App\Services\Import\ImportRunner;
use App\Services\Maintenance\Maintenance;
use App\Services\Maintenance\MaintenanceRefused;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Services\Register\AssetRegister;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/** Two people have the same page open and both press a button: the second one's page shows what was true a moment ago. tests/fixtures/assets-race.php does the same with six real processes. */
class SameMomentTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        $this->asset = $this->approvedAsset($this->team, $this->admin, $this->member($this->team, Role::AssetManager), ['barcode' => 'SM-1', 'lifecycle' => 'in_service']);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    private function told(string ...$actions): int
    {
        return AuditEntry::query()->whereIn('action', $actions)->count();
    }

    public function test_a_job_that_was_cancelled_cannot_be_finished_from_a_page_opened_before(): void
    {
        $this->inOrg(function () {
            $work = app(Maintenance::class);
            $first = $work->raise($this->admin, ['asset_id' => $this->asset->id, 'title' => 'Service', 'due_on' => '2026-12-08']);
            $second = WorkOrder::query()->findOrFail($first->id);

            $work->cancel($this->admin, $first, 'Not needed');

            try {
                $work->complete($this->admin, $second, 5000, null);
                $this->fail('finished after it was cancelled');
            } catch (MaintenanceRefused) {
                $this->assertSame(1, $this->told('maintenance.work_order_cancelled', 'maintenance.work_order_completed'));
            }
        });
    }

    public function test_one_import_gets_one_decision(): void
    {
        Bus::fake();
        $approver = $this->member($this->team, Role::AssetManager);

        $this->inOrg(function () use ($approver) {
            $first = ImportBatch::forceCreate(['kind' => 'asset_register', 'status' => ImportStatus::AwaitingApproval, 'original_name' => 'a.csv', 'stored_path' => 'imports/none.csv', 'format' => 'csv', 'size_bytes' => 1, 'file_hash' => str_repeat('a', 64), 'batch_key' => Str::random(20), 'uploaded_by' => $this->admin->id]);
            $second = ImportBatch::query()->findOrFail($first->id);
            $imports = app(ImportRunner::class);

            $imports->decide($approver, $first, false, 'Wrong file');

            try {
                $imports->decide($approver, $second, true);
                $this->fail('approved after it was turned down');
            } catch (ApprovalRefused) {
                $this->assertSame(1, $this->told('import.approved', 'import.rejected'));
                $this->assertSame(ImportStatus::Rejected, $first->fresh()->status);
            }
        });
    }

    public function test_one_administrator_always_stays(): void
    {
        $other = $this->member($this->team, Role::SystemAdministrator);

        $this->inOrg(function () use ($other) {
            $mine = RoleAssignment::query()->where('user_id', $this->admin->id)->firstOrFail();
            $theirs = RoleAssignment::query()->where('user_id', $other->id)->firstOrFail();
            $roles = app(RoleAssignments::class);

            $roles->revoke($this->admin, $theirs, 'console');
            $this->assertThrows(fn () => $roles->revoke($other, $mine, 'console'), ValidationException::class);
            $this->assertSame(1, RoleAssignment::query()->where('role', Role::SystemAdministrator)->count());
        });
    }

    public function test_a_scan_that_arrives_after_the_count_closed_is_not_counted(): void
    {
        $officer = $this->member($this->team, Role::VerificationOfficer);

        $this->inOrg(function () use ($officer) {
            $projects = app(VerificationProjects::class);
            $project = $projects->create($this->admin, ['name' => 'Count', 'period_start' => '2026-12-07', 'period_end' => '2026-12-08']);
            $projects->setVerifiers($this->admin, $project, [$officer->id]);
            $projects->activate($this->admin, $project);
            // The count closes between the first look at the project and the moment the scan is saved.
            VerificationProject::retrieved(function (VerificationProject $seen) use ($projects) {
                static $done = false;

                if (! $done && $done = true) {
                    $projects->close($this->admin, VerificationProject::query()->findOrFail($seen->id));
                }
            });

            app(VerificationSync::class)->submit($officer, 'device-1', [['key' => Str::random(32), 'project_id' => $project->id, 'code' => 'SM-1', 'outcome' => 'present', 'verified_at' => now()->toIso8601String()]]);

            $this->assertSame(0, VerificationRecord::query()->count());
            $this->assertSame(1, VerificationDiscrepancy::query()->where('type', 'not_scanned')->count());
        });
    }

    public function test_a_reconciliation_started_twice_is_one_run(): void
    {
        Bus::fake();

        $this->inOrg(function () {
            ImportBatch::forceCreate(['kind' => 'financial_register', 'status' => ImportStatus::Applied, 'applied_at' => now(), 'options' => ['as_at' => '2026-03-31'], 'original_name' => 'f.csv', 'stored_path' => 'imports/none.csv', 'format' => 'csv', 'size_bytes' => 1, 'file_hash' => str_repeat('b', 64), 'batch_key' => Str::random(20), 'uploaded_by' => $this->admin->id]);
            $runs = app(ReconciliationRuns::class);

            $this->assertSame($runs->start($this->admin, [])->id, $runs->start($this->admin, [])->id);
            $this->assertSame(1, ReconciliationRun::query()->count());
        });
    }

    public function test_a_plan_that_was_switched_off_makes_no_job(): void
    {
        $this->inOrg(function () {
            $work = app(Maintenance::class);
            $plan = $work->createPlan($this->admin, ['name' => 'Service', 'asset_id' => $this->asset->id, 'interval_days' => 30, 'next_due_on' => '2026-12-07']);
            MaintenancePlan::retrieved(fn (MaintenancePlan $seen) => MaintenancePlan::query()->whereKey($seen->id)->toBase()->update(['active' => false]));

            $this->assertSame(0, $work->generateDue());
            $this->assertSame(0, WorkOrder::query()->where('maintenance_plan_id', $plan->id)->count());
        });
    }

    public function test_the_second_screen_of_a_new_person_gets_the_account_the_first_one_made(): void
    {
        $uuid = (string) Str::uuid();
        $first = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertSame($first->id, app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)->id);
        $this->assertSame(1, User::query()->where('email', 'new@example.test')->count());
    }

    public function test_a_search_for_a_percent_sign_finds_only_that(): void
    {
        $this->inOrg(function () {
            $this->asset->forceFill(['description' => 'Pump at 100% load', 'notes' => null])->saveQuietly();
            $this->actingAs($this->admin);
            $find = fn (string $words): int => app(AssetRegister::class)->query($this->admin, ['q' => $words])->count();

            $this->assertSame([1, 0, 0], [$find('100% LOAD'), $find('1%load'), $find('p_mp')]);
        });
    }
}
