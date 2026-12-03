<?php

namespace Tests\Feature\Verification;

use App\Enums\DiscrepancyType;
use App\Enums\Role;
use App\Enums\VerificationStatus;
use App\Models\Asset;
use App\Models\Department;
use App\Models\Location;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Verification\ProjectScope;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationReview;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

class ProjectLifecycleTest extends TestCase
{
    use BuildsVerification;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVerification();
    }

    protected function tearDown(): void
    {
        $this->tearDownVerification();
        parent::tearDown();
    }

    private function projects(): VerificationProjects
    {
        return app(VerificationProjects::class);
    }

    public function test_the_state_machine_matches_the_golden_table(): void
    {
        $golden = ['draft' => ['active'], 'active' => ['closed'], 'closed' => []];
        $actual = [];

        foreach (VerificationStatus::cases() as $status) {
            $actual[$status->value] = array_map(fn ($s) => $s->value, $status->next());
        }

        $this->assertSame($golden, $actual);
    }

    public function test_a_project_cannot_start_without_verifiers_or_without_anything_to_verify(): void
    {
        $room = CurrentOrganisation::run($this->team->id, fn () => Location::query()->create(['code' => 'EMPTY', 'name' => 'Empty room', 'depth' => 0]));
        $empty = $this->project(['location_id' => $room->id], false, []);

        CurrentOrganisation::run($this->team->id, function () use ($empty): void {
            try {
                $this->projects()->activate($this->manager, $empty);
                $this->fail('no verifiers');
            } catch (VerificationRefused $e) {
                $this->assertStringContainsString('verifier', $e->getMessage());
            }

            $this->projects()->setVerifiers($this->manager, $empty, [$this->verifier->id]);

            try {
                $this->projects()->activate($this->manager, $empty);
                $this->fail('nothing in scope');
            } catch (VerificationRefused $e) {
                $this->assertStringContainsString('Nothing in the register', $e->getMessage());
            }
        });
    }

    public function test_only_people_whose_role_allows_scanning_can_be_named(): void
    {
        $project = $this->project([], false, []);

        CurrentOrganisation::run($this->team->id, function () use ($project): void {
            $this->expectException(VerificationRefused::class);
            $this->projects()->setVerifiers($this->manager, $project, [$this->supervisor->id]);
        });
    }

    public function test_a_running_project_keeps_its_scope_and_dates(): void
    {
        $project = $this->project();

        CurrentOrganisation::run($this->team->id, function () use ($project): void {
            $this->expectException(VerificationRefused::class);
            $this->projects()->update($this->manager, $project, ['name' => 'Changed', 'period_start' => '2026-01-01', 'period_end' => '2026-01-02']);
        });
    }

    public function test_closing_flags_every_asset_nobody_scanned_and_only_those(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode), $this->scan($project, $this->assets[1]->asset_number)]);

        CurrentOrganisation::run($this->team->id, function () use ($project): void {
            $closed = $this->projects()->close($this->manager, $project);
            $this->assertSame(VerificationStatus::Closed, $closed->status);
            $this->assertSame(4, $closed->expected_count);

            $notScanned = VerificationDiscrepancy::query()->where('project_id', $project->id)->where('type', DiscrepancyType::NotScanned->value)->pluck('asset_id')->sort()->values()->all();
            $this->assertSame([$this->assets[2]->id, $this->assets[3]->id], $notScanned);
        });

        $this->assertSame(VerificationStatus::Closed, $project->fresh()->status);
    }

    public function test_after_closing_no_scan_is_counted(): void
    {
        $project = $this->project();
        CurrentOrganisation::run($this->team->id, fn () => $this->projects()->close($this->manager, $project));

        $result = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);

        $this->assertSame('rejected', $result[0]['status']);
        $this->assertSame('project_not_running', $result[0]['error']);
    }

    public function test_results_are_approved_only_when_every_discrepancy_is_decided_and_by_someone_who_took_no_part(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);
        $outsider = $this->member($this->team, Role::AssetManager);

        CurrentOrganisation::run($this->team->id, function () use ($project, $outsider): void {
            $this->projects()->close($this->manager, $project);

            // Someone who closed it, someone assigned, and someone who scanned: none may approve.
            foreach ([$this->manager, $this->verifier, $this->otherVerifier] as $person) {
                try {
                    $this->projects()->review($person, $project, null);
                    $this->fail('a person who took part approved the results');
                } catch (ApprovalRefused $e) {
                    $this->assertStringContainsString('cannot approve', $e->getMessage());
                }
            }

            try {
                $this->projects()->review($outsider, $project, null);
                $this->fail('open discrepancies');
            } catch (VerificationRefused $e) {
                $this->assertStringContainsString('still open', $e->getMessage());
            }

            foreach (VerificationDiscrepancy::query()->where('project_id', $project->id)->get() as $d) {
                app(VerificationReview::class)->decide($outsider, $d, false, 'Explained: stored off site');
            }

            $reviewed = $this->projects()->review($outsider, $project, 'All decided.');
            $this->assertTrue($reviewed->isReviewed());
            $this->assertSame($outsider->id, $reviewed->reviewed_by);

            $this->expectException(VerificationRefused::class);
            $this->projects()->review($outsider, $project);
        });
    }

    public function test_every_step_is_in_the_audit_trail_and_the_chain_still_verifies(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor'])]);
        CurrentOrganisation::run($this->team->id, fn () => $this->projects()->close($this->manager, $project));

        $actions = DB::table('audit_entries')->where('chain', $this->team->id)->pluck('action')->all();

        foreach (['verification.project.created', 'verification.project.verifiers_changed', 'verification.project.activated', 'verification.record.recorded', 'verification.project.closed'] as $action) {
            $this->assertContains($action, $actions, $action);
        }

        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
    }

    public function test_the_scope_covers_a_department_a_place_with_everything_inside_it_and_never_retired_or_archived_assets(): void
    {
        CurrentOrganisation::run($this->team->id, function (): void {
            $room = Location::query()->create(['code' => 'R1', 'name' => 'Room 1', 'parent_id' => $this->structure['location']->id, 'depth' => 1]);
            $other = Department::query()->create(['code' => 'OPS', 'name' => 'Operations']);
            $this->assets[0]->forceFill(['location_id' => $room->id])->save();
            $this->assets[1]->forceFill(['department_id' => $other->id])->save();
            $this->assets[2]->forceFill(['archived_at' => now()])->save();
            $this->assets[3]->forceFill(['lifecycle' => 'retired'])->save();

            $scope = app(ProjectScope::class);
            $byPlace = $this->projectModel(['location_id' => $this->structure['location']->id]);
            $this->assertEqualsCanonicalizing([$this->assets[0]->id, $this->assets[1]->id], $scope->assets($byPlace)->pluck('assets.id')->all());

            $byRoom = $this->projectModel(['location_id' => $room->id]);
            $this->assertSame([$this->assets[0]->id], $scope->assets($byRoom)->pluck('assets.id')->all());

            $byDepartment = $this->projectModel(['department_id' => $other->id]);
            $this->assertSame([$this->assets[1]->id], $scope->assets($byDepartment)->pluck('assets.id')->all());

            $this->assertTrue($scope->contains($byRoom, Asset::query()->find($this->assets[0]->id)));
            $this->assertFalse($scope->contains($byRoom, Asset::query()->find($this->assets[1]->id)));
            $this->assertFalse($scope->contains($byPlace, Asset::query()->find($this->assets[3]->id)));
        });
    }

    /** @param  array<string, mixed>  $scope */
    private function projectModel(array $scope): VerificationProject
    {
        return $this->projects()->create($this->manager, $scope + ['name' => 'Scoped', 'period_start' => now()->toDateString(), 'period_end' => now()->addDay()->toDateString()]);
    }

    public function test_one_organisation_never_sees_another_organisations_project(): void
    {
        $project = $this->project();
        [$otherTeam] = $this->company('Rival Ltd');

        CurrentOrganisation::run($otherTeam->id, function () use ($project): void {
            $this->assertNull(VerificationProject::query()->find($project->id));
        });
    }
}
