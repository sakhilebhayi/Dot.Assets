<?php

namespace Tests\Feature\Register;

use App\Enums\ApprovalKind;
use App\Enums\ApprovalStatus;
use App\Enums\AssetLifecycle;
use App\Enums\Role;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Register\ApprovalWorkflow;
use App\Services\Register\AssetChanges;
use App\Support\CurrentOrganisation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class AssetChangesTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    private function changes(): AssetChanges
    {
        return app(AssetChanges::class);
    }

    public function test_a_new_asset_waits_for_a_second_person_and_leaves_history(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::AssetManager);
        $s = $this->structure($team);

        CurrentOrganisation::run($team->id, function () use ($creator, $approver, $s) {
            $asset = $this->changes()->create($creator, ['description' => 'Dell laptop', 'category_id' => $s['category']->id, 'department_id' => $s['department']->id, 'acquisition_cost_cents' => 1999900]);

            $this->assertTrue($asset->pending_approval);
            $this->assertSame('A-000001', $asset->asset_number);
            $this->assertSame(AssetLifecycle::Planned, $asset->lifecycle);

            $request = $asset->approvals()->firstOrFail();
            $this->assertSame(ApprovalKind::Creation, $request->kind);

            $field = AssetChange::query()->where('asset_id', $asset->id)->where('field', 'description')->firstOrFail();
            $this->assertNull($field->previous_value);
            $this->assertSame('Dell laptop', $field->new_value);
            $this->assertSame('pending', $field->approval_status);

            app(ApprovalWorkflow::class)->decide($approver, $request, true, 'Checked against the invoice');

            $this->assertFalse($asset->fresh()->pending_approval);
            $this->assertSame(ApprovalStatus::Approved, $request->fresh()->status);
            $this->assertTrue(app(AuditLog::class)->verify($asset->organisation_id)['ok']);
        });
    }

    public function test_the_person_who_proposed_cannot_approve_their_own_request(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);

        CurrentOrganisation::run($team->id, function () use ($creator) {
            $asset = $this->changes()->create($creator, ['description' => 'Printer']);
            $request = $asset->approvals()->firstOrFail();

            $this->expectException(ApprovalRefused::class);
            $this->expectExceptionMessage('your own');
            app(ApprovalWorkflow::class)->decide($creator, $request, true);
        });
    }

    public function test_a_person_without_the_approve_right_cannot_decide(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);
        $reader = $this->member($team, Role::ReadOnly);

        CurrentOrganisation::run($team->id, function () use ($creator, $reader) {
            $request = $this->changes()->create($creator, ['description' => 'Printer'])->approvals()->firstOrFail();

            $this->expectException(ApprovalRefused::class);
            app(ApprovalWorkflow::class)->decide($reader, $request, true);
        });
    }

    public function test_a_cost_centre_manager_can_only_decide_for_their_own_cost_centre(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);
        $mine = $this->structure($team);
        $other = $this->structure($team, 'B');
        $manager = $this->member($team, Role::CostCentreManager, null, $mine['cost_centre']->id);

        CurrentOrganisation::run($team->id, function () use ($creator, $manager, $mine, $other) {
            $inside = $this->changes()->create($creator, ['description' => 'In', 'cost_centre_id' => $mine['cost_centre']->id])->approvals()->firstOrFail();
            $outside = $this->changes()->create($creator, ['description' => 'Out', 'cost_centre_id' => $other['cost_centre']->id])->approvals()->firstOrFail();

            app(ApprovalWorkflow::class)->decide($manager, $inside, true);
            $this->assertSame(ApprovalStatus::Approved, $inside->fresh()->status);

            $this->expectException(ApprovalRefused::class);
            app(ApprovalWorkflow::class)->decide($manager, $outside, true);
        });
    }

    public function test_a_rejected_creation_is_archived_not_erased(): void
    {
        [$team] = $this->company();
        $creator = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);

        CurrentOrganisation::run($team->id, function () use ($creator, $approver) {
            $asset = $this->changes()->create($creator, ['description' => 'Duplicate']);
            $request = $asset->approvals()->firstOrFail();

            try {
                app(ApprovalWorkflow::class)->decide($approver, $request, false);
                $this->fail('a rejection needs a reason');
            } catch (ApprovalRefused) {
                $this->assertSame(ApprovalStatus::Pending, $request->fresh()->status);
            }

            app(ApprovalWorkflow::class)->decide($approver, $request, false, 'Already registered as A-000009');

            $this->assertTrue($asset->fresh()->isArchived());
            $this->assertSame(ApprovalStatus::Rejected, $request->fresh()->status);
            $this->assertDatabaseHas('audit_entries', ['action' => 'asset.creation.rejected', 'approval_status' => 'rejected']);
        });
    }

    public function test_plain_fields_apply_at_once_and_sensitive_ones_wait(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $s = $this->structure($team);
        $asset = $this->approvedAsset($team, $manager, $approver, ['department_id' => $s['department']->id]);
        $second = $this->structure($team, 'B');

        CurrentOrganisation::run($team->id, function () use ($manager, $approver, $asset, $second) {
            $result = $this->changes()->update($manager, $asset, [
                'description' => 'Dell laptop (renamed)', 'department_id' => $second['department']->id, 'current_value_cents' => 1000000, 'custodian_id' => $second['custodian']->id,
            ], 'Reorganisation');

            $this->assertSame(['description'], $result['applied']);
            $this->assertCount(3, $result['requests'], 'transfer, value change and reassignment each become a request');
            $fresh = $asset->fresh();
            $this->assertSame('Dell laptop (renamed)', $fresh->description);
            $this->assertNotEquals($second['department']->id, $fresh->department_id, 'the transfer has not happened yet');
            $this->assertSame(1200000, $fresh->current_value_cents);

            foreach ($result['requests'] as $request) {
                app(ApprovalWorkflow::class)->decide($approver, $request, true);
            }

            $fresh = $asset->fresh();
            $this->assertSame($second['department']->id, $fresh->department_id);
            $this->assertSame(1000000, $fresh->current_value_cents);
            $this->assertSame($second['custodian']->id, $fresh->custodian_id);

            $history = AssetChange::query()->where('asset_id', $asset->id)->where('field', 'current_value_cents')->orderByDesc('id')->firstOrFail();
            $this->assertSame('1200000', $history->previous_value);
            $this->assertSame('1000000', $history->new_value);
            $this->assertSame('approved', $history->approval_status);
            $this->assertSame('Reorganisation', $history->reason);
            $this->assertTrue(app(AuditLog::class)->verify($asset->organisation_id)['ok']);
        });
    }

    public function test_a_sensitive_change_needs_a_reason(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        $this->expectException(ValidationException::class);
        CurrentOrganisation::run($team->id, fn () => $this->changes()->update($manager, $asset, ['acquisition_cost_cents' => 1], ''));
    }

    public function test_an_unchanged_field_makes_no_history(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        CurrentOrganisation::run($team->id, function () use ($manager, $asset) {
            $before = AssetChange::query()->count();
            $result = $this->changes()->update($manager, $asset, ['description' => 'Laptop', 'acquisition_cost_cents' => '1500000']);

            $this->assertSame([], $result['applied']);
            $this->assertSame($before, AssetChange::query()->count());
        });
    }

    public function test_the_lifecycle_moves_follow_the_golden_table(): void
    {
        $golden = [
            'planned' => ['procured'], 'procured' => ['received'], 'received' => ['registered'], 'registered' => ['tagged'], 'tagged' => ['assigned'],
            'assigned' => ['in_service'], 'in_service' => ['transferred', 'under_maintenance', 'retired'], 'transferred' => ['in_service'],
            'under_maintenance' => ['in_service', 'retired'], 'retired' => ['disposed', 'in_service'], 'disposed' => [],
        ];

        $actual = [];

        foreach (AssetLifecycle::cases() as $state) {
            $actual[$state->value] = array_map(fn (AssetLifecycle $s) => $s->value, $state->next());
        }

        $this->assertSame($golden, $actual);
        $this->assertSame(['retired', 'disposed'], array_values(array_map(fn ($s) => $s->value, array_filter(AssetLifecycle::cases(), fn ($s) => $s->needsApproval()))));
    }

    public function test_an_ordinary_move_applies_and_retiring_waits_for_a_second_person(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        CurrentOrganisation::run($team->id, function () use ($manager, $approver, $asset) {
            foreach ([AssetLifecycle::Procured, AssetLifecycle::Received, AssetLifecycle::Registered, AssetLifecycle::Tagged, AssetLifecycle::Assigned, AssetLifecycle::InService] as $to) {
                $this->assertNull($this->changes()->transition($manager, $asset, $to, 'Next step'));
            }

            $this->assertSame(AssetLifecycle::InService, $asset->fresh()->lifecycle);

            try {
                $this->changes()->transition($manager, $asset, AssetLifecycle::Disposed, 'Too early');
                $this->fail('in service cannot be disposed directly');
            } catch (ValidationException) {
                $this->assertSame(AssetLifecycle::InService, $asset->fresh()->lifecycle);
            }

            $request = $this->changes()->transition($manager, $asset, AssetLifecycle::Retired, 'End of life');
            $this->assertInstanceOf(ApprovalRequest::class, $request);
            $this->assertSame(AssetLifecycle::InService, $asset->fresh()->lifecycle);

            app(ApprovalWorkflow::class)->decide($approver, $request, true);
            $this->assertSame(AssetLifecycle::Retired, $asset->fresh()->lifecycle);

            $writeOff = $this->changes()->transition($manager, $asset, AssetLifecycle::Disposed, 'Stolen', true);
            $this->assertSame(ApprovalKind::WriteOff, $writeOff->kind);
            app(ApprovalWorkflow::class)->decide($approver, $writeOff, true);
            $this->assertSame(AssetLifecycle::Disposed, $asset->fresh()->lifecycle);

            $this->expectException(ValidationException::class);
            $this->changes()->update($manager, $asset, ['notes' => 'edit after disposal']);
        });
    }

    public function test_archive_only_after_planned_or_disposed_and_it_can_be_restored(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        CurrentOrganisation::run($team->id, function () use ($manager, $asset) {
            $this->changes()->archive($manager, $asset, 'Entered by mistake');
            $this->assertTrue($asset->fresh()->isArchived());

            $this->changes()->restore($manager, $asset, 'It was real');
            $this->assertFalse($asset->fresh()->isArchived());

            $this->changes()->transition($manager, $asset, AssetLifecycle::Procured, 'Bought');

            $this->expectException(ValidationException::class);
            $this->changes()->archive($manager, $asset, 'Not allowed while it is being procured');
        });
    }

    public function test_history_rows_cannot_be_rewritten(): void
    {
        [$team] = $this->company();
        $manager = $this->member($team, Role::AssetManager);
        $approver = $this->member($team, Role::FinanceManager);
        $asset = $this->approvedAsset($team, $manager, $approver);

        $this->expectException(QueryException::class);
        DB::table('asset_changes')->where('asset_id', $asset->id)->update(['new_value' => 'forged']);
    }

    public function test_asset_numbers_barcodes_and_tags_are_unique_inside_an_organisation_only(): void
    {
        [$a] = $this->company('A');
        [$b] = $this->company('B');
        $ua = $this->member($a, Role::AssetManager);
        $ub = $this->member($b, Role::AssetManager);

        CurrentOrganisation::run($a->id, fn () => $this->changes()->create($ua, ['description' => 'x', 'barcode' => 'B-1', 'rfid_tag' => 'R-1']));
        CurrentOrganisation::run($b->id, fn () => $this->changes()->create($ub, ['description' => 'y', 'barcode' => 'B-1', 'rfid_tag' => 'R-1']));

        $this->assertSame(2, Asset::query()->forOrganisation($a->id)->count() + Asset::query()->forOrganisation($b->id)->count());

        $this->expectException(UniqueConstraintViolationException::class);
        CurrentOrganisation::run($a->id, fn () => $this->changes()->create($ua, ['description' => 'z', 'barcode' => 'B-1']));
    }
}
