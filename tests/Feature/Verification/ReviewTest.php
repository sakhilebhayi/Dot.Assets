<?php

namespace Tests\Feature\Verification;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Register\AssetChanges;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationReview;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/** A supervisor decides a finding: the register changes only through AssetChanges, only for someone other than the verifier, and never over a register that moved on. */
class ReviewTest extends TestCase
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

    private function finding(DiscrepancyType $type, ?int $asset = 0): VerificationDiscrepancy
    {
        return CurrentOrganisation::run($this->team->id, fn () => VerificationDiscrepancy::query()->where('type', $type->value)->where('asset_id', $this->assets[$asset]->id)->firstOrFail());
    }

    private function decide(User $who, VerificationDiscrepancy $d, bool $accept, ?string $note = null): VerificationDiscrepancy
    {
        return CurrentOrganisation::run($this->team->id, fn () => app(VerificationReview::class)->decide($who, $d, $accept, $note));
    }

    public function test_accepting_a_location_finding_moves_the_asset_through_the_one_writer_with_a_full_trail(): void
    {
        $project = $this->project();
        $annex = CurrentOrganisation::run($this->team->id, fn () => Location::query()->create(['code' => 'ANNEX', 'name' => 'Annex', 'depth' => 0]));
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['location_id' => $annex->id])]);

        $done = $this->decide($this->supervisor, $this->finding(DiscrepancyType::LocationMismatch), true, 'Moved last week');

        $this->assertSame(DiscrepancyStatus::Accepted, $done->status);
        $this->assertTrue($done->register_changed);
        $this->assertSame($this->supervisor->id, $done->decided_by);

        CurrentOrganisation::run($this->team->id, function () use ($annex, $project): void {
            $asset = Asset::query()->find($this->assets[0]->id);
            $this->assertSame($annex->id, $asset->location_id);
            $this->assertSame($this->structure['location']->id, $asset->previous_location_id);

            $change = AssetChange::query()->where('asset_id', $asset->id)->where('field', 'location_id')->latest('id')->first();
            $this->assertSame('verification:'.$project->id, $change->source);
            $this->assertSame($this->supervisor->id, $change->user_id);
            $this->assertStringContainsString('Moved last week', (string) $change->reason);
        });

        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
    }

    public function test_a_condition_and_a_custodian_finding_update_the_register_too(): void
    {
        $project = $this->project();
        $person = CurrentOrganisation::run($this->team->id, fn () => Custodian::query()->create(['name' => 'Lee Else']));
        $this->send($this->verifier, [
            $this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor']),
            $this->scan($project, $this->assets[1]->barcode, ['custodian_confirmed' => false, 'custodian_id' => $person->id]),
        ]);

        $this->decide($this->supervisor, $this->finding(DiscrepancyType::ConditionChange), true);
        $this->decide($this->supervisor, $this->finding(DiscrepancyType::CustodianMismatch, 1), true);

        CurrentOrganisation::run($this->team->id, function () use ($person): void {
            $this->assertSame('poor', Asset::query()->find($this->assets[0]->id)->condition->value);
            $this->assertSame($person->id, Asset::query()->find($this->assets[1]->id)->custodian_id);
        });
    }

    public function test_a_custodian_finding_with_nobody_named_cannot_update_the_register(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['custodian_confirmed' => false])]);

        $this->expectException(VerificationRefused::class);
        $this->decide($this->supervisor, $this->finding(DiscrepancyType::CustodianMismatch), true);
    }

    public function test_the_verifier_cannot_decide_their_own_finding(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor'])]);
        CurrentOrganisation::run($this->team->id, fn () => RoleAssignment::query()->create(['user_id' => $this->verifier->id, 'role' => Role::AssetManager]));
        app(AccessResolver::class)->flush();

        try {
            $this->decide($this->verifier, $this->finding(DiscrepancyType::ConditionChange), true);
            $this->fail('own finding');
        } catch (ApprovalRefused $e) {
            $this->assertStringContainsString('cannot approve', $e->getMessage());
        }

        $this->assertSame(DiscrepancyStatus::Open, $this->finding(DiscrepancyType::ConditionChange)->status);
    }

    public function test_resolving_needs_a_reason_and_leaves_the_register_alone(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor'])]);
        $d = $this->finding(DiscrepancyType::ConditionChange);

        try {
            $this->decide($this->supervisor, $d, false);
            $this->fail('no reason');
        } catch (VerificationRefused $e) {
            $this->assertStringContainsString('Say why', $e->getMessage());
        }

        $resolved = $this->decide($this->supervisor, $d, false, 'Photographed; scratch is cosmetic');
        $this->assertSame(DiscrepancyStatus::Resolved, $resolved->status);
        $this->assertFalse($resolved->register_changed);
        CurrentOrganisation::run($this->team->id, fn () => $this->assertSame('good', Asset::query()->find($this->assets[0]->id)->condition->value));
    }

    public function test_a_register_that_changed_since_the_finding_is_not_overwritten(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor'])]);
        CurrentOrganisation::run($this->team->id, fn () => app(AssetChanges::class)->update($this->manager, Asset::query()->find($this->assets[0]->id), ['condition' => 'fair'], 'Re-assessed'));

        try {
            $this->decide($this->supervisor, $this->finding(DiscrepancyType::ConditionChange), true);
            $this->fail('stale');
        } catch (VerificationRefused $e) {
            $this->assertStringContainsString('has changed since', $e->getMessage());
        }

        $this->assertSame(DiscrepancyStatus::Open, $this->finding(DiscrepancyType::ConditionChange)->status);
    }

    public function test_accepting_an_asset_nobody_can_find_marks_it_missing_and_a_decision_is_final(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['outcome' => 'not_found'])]);
        $d = $this->finding(DiscrepancyType::NotFound);

        $this->decide($this->supervisor, $d, true, 'Searched twice');

        CurrentOrganisation::run($this->team->id, fn () => $this->assertSame('missing', Asset::query()->find($this->assets[0]->id)->status->value));

        $this->expectException(VerificationRefused::class);
        $this->decide($this->supervisor, $d->fresh(), true);
    }

    public function test_accepting_an_unregistered_find_changes_no_register_row(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, 'FOUND-ONE')]);
        $d = CurrentOrganisation::run($this->team->id, fn () => VerificationDiscrepancy::query()->where('type', DiscrepancyType::Unregistered->value)->firstOrFail());
        $before = CurrentOrganisation::run($this->team->id, fn () => Asset::query()->count());

        $done = $this->decide($this->supervisor, $d, true, 'To be registered');

        $this->assertFalse($done->register_changed);
        CurrentOrganisation::run($this->team->id, fn () => $this->assertSame($before, Asset::query()->count()));
    }

    public function test_a_supervisor_confined_to_another_department_cannot_decide_this_assets_finding(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor'])]);
        $elsewhere = CurrentOrganisation::run($this->team->id, fn () => Department::query()->create(['code' => 'ELSE', 'name' => 'Elsewhere']));
        $narrow = $this->member($this->team, Role::AssetManager, $elsewhere->id);

        $this->expectException(ApprovalRefused::class);
        $this->decide($narrow, $this->finding(DiscrepancyType::ConditionChange), true);
    }
}
