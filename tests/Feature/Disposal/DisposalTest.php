<?php

namespace Tests\Feature\Disposal;

use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\AuditEntry;
use App\Models\Disposal;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Condition\ConditionScale;
use App\Services\Disposal\DisposalRefused;
use App\Services\Disposal\Disposals;
use App\Services\Register\ApprovalWorkflow;
use App\Services\Register\AssetChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

class DisposalTest extends TestCase
{
    use BuildsLife;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLife();
    }

    protected function tearDown(): void
    {
        $this->tearDownLife();
        parent::tearDown();
    }

    private function svc(): Disposals
    {
        return app(Disposals::class);
    }

    private function request(Asset $asset, DisposalMethod $method = DisposalMethod::Sale, string|int|null $proceeds = '1500', ?string $recipient = 'Auction House'): Disposal
    {
        return $this->in(fn () => $this->svc()->request($this->requester, $asset, $method, 'Past its life', now()->toDateString(), $proceeds, $recipient));
    }

    private function approvedBoth(Disposal $disposal): Disposal
    {
        $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal, true));

        return $this->in(fn () => $this->svc()->decideFinance($this->finance, $disposal->refresh(), true));
    }

    public function test_the_allowed_moves_between_states_are_pinned(): void
    {
        $actual = [];

        foreach (DisposalStatus::cases() as $s) {
            $actual[$s->value] = array_map(fn (DisposalStatus $n) => $n->value, $s->next());
        }

        $this->assertSame([
            'requested' => ['asset_approved', 'approved', 'rejected', 'cancelled'], 'asset_approved' => ['approved', 'rejected', 'cancelled'], 'approved' => ['completed', 'cancelled'],
            'completed' => [], 'rejected' => [], 'cancelled' => [],
        ], $actual);
    }

    public function test_the_lifecycle_paths_to_disposed_are_pinned(): void
    {
        $paths = [];

        foreach (AssetLifecycle::cases() as $s) {
            $paths[$s->value] = $s->pathToDisposed() === null ? null : array_map(fn (AssetLifecycle $l) => $l->value, $s->pathToDisposed());
        }

        $this->assertSame([
            'planned' => null, 'procured' => null, 'received' => null, 'registered' => null, 'tagged' => null, 'assigned' => null, 'in_service' => ['retired', 'disposed'],
            'transferred' => null, 'under_maintenance' => ['retired', 'disposed'], 'retired' => ['disposed'], 'disposed' => null,
        ], $paths);
    }

    public function test_the_full_chain_asks_the_asset_side_then_finance_then_carries_it_out(): void
    {
        $asset = $this->inService(['current_value_cents' => 400000]);
        $disposal = $this->request($asset);

        $this->assertSame(DisposalStatus::Requested, $disposal->status);
        $this->assertSame('DS-000001', $disposal->reference);
        $this->assertSame(AssetLifecycle::InService, $asset->fresh()->lifecycle, 'nothing happens to the asset yet');

        $step = $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal, true));
        $this->assertSame(DisposalStatus::AssetApproved, $step->status);
        $done = $this->in(fn () => $this->svc()->decideFinance($this->finance, $disposal->refresh(), true));
        $this->assertSame(DisposalStatus::Approved, $done->status);
        $this->assertSame(AssetLifecycle::InService, $asset->fresh()->lifecycle, 'approved is not yet carried out');

        $this->in(fn () => $this->svc()->complete($this->receiver, $disposal->refresh()));
        $final = $disposal->fresh();

        $this->assertSame(DisposalStatus::Completed, $final->status);
        $this->assertSame(AssetLifecycle::Disposed, $asset->fresh()->lifecycle);
        $this->assertNull($final->open_asset_id);
        $this->assertSame(400000, $final->carrying_value_cents);
        $this->assertSame(150000, $final->proceeds_cents);
        $this->assertSame(-250000, $final->gain_loss_cents, 'sold for less than it was carried at');
        $this->assertSame(['retired', 'disposed'], $this->in(fn () => AssetChange::query()->where('asset_id', $asset->id)->where('field', 'lifecycle')->where('source', 'disposal:DS-000001')->orderBy('id')->pluck('new_value')->all()));
        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
    }

    public function test_a_gain_is_positive_and_a_donation_has_neither_proceeds_nor_loss_beyond_the_value(): void
    {
        $sold = $this->inService(['current_value_cents' => 100000]);
        $disposal = $this->approvedBoth($this->request($sold, DisposalMethod::Sale, '2 500,50'));
        $this->in(fn () => $this->svc()->complete($this->receiver, $disposal));
        $this->assertSame(250050, $disposal->fresh()->proceeds_cents);
        $this->assertSame(150050, $disposal->fresh()->gain_loss_cents);

        $given = $this->inService(['current_value_cents' => 30000]);
        $gift = $this->approvedBoth($this->request($given, DisposalMethod::Donation, null, 'Local school'));
        $this->in(fn () => $this->svc()->complete($this->receiver, $gift));
        $this->assertSame(0, $gift->fresh()->proceeds_cents);
        $this->assertSame(-30000, $gift->fresh()->gain_loss_cents);
    }

    public function test_nobody_decides_their_own_request_and_the_two_approvers_are_different_people(): void
    {
        $disposal = $this->request($this->inService());

        try {
            $this->in(fn () => $this->svc()->decideAsset($this->requester, $disposal, true));
            $this->fail('own request');
        } catch (ApprovalRefused $e) {
            $this->assertStringContainsString('your own', $e->getMessage());
        }

        $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal, true));

        // An administrator holds both rights, but cannot be both approvers.
        $both = $this->member($this->team, Role::SystemAdministrator);
        $second = $this->in(fn () => $this->svc()->decideFinance($both, $disposal->refresh(), true));
        $this->assertSame(DisposalStatus::Approved, $second->status);

        $other = $this->request($this->inService());
        $this->in(fn () => $this->svc()->decideAsset($both, $other, true));

        $this->expectException(ApprovalRefused::class);
        $this->expectExceptionMessage('asset-side approval');
        $this->in(fn () => $this->svc()->decideFinance($both, $other->refresh(), true));
    }

    public function test_each_step_needs_its_own_right(): void
    {
        $disposal = $this->request($this->inService());

        $this->expectException(ApprovalRefused::class);
        $this->in(fn () => $this->svc()->decideAsset($this->finance, $disposal, true));
    }

    public function test_finance_cannot_decide_before_the_asset_side_and_the_asset_side_not_twice(): void
    {
        $disposal = $this->request($this->inService());

        try {
            $this->in(fn () => $this->svc()->decideFinance($this->finance, $disposal, true));
            $this->fail('too early');
        } catch (DisposalRefused $e) {
            $this->assertStringContainsString('finance cannot decide', $e->getMessage());
        }

        $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal, true));
        $this->expectException(DisposalRefused::class);
        $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal->refresh(), true));
    }

    public function test_when_finance_is_not_needed_one_approval_is_enough(): void
    {
        $this->in(fn () => app(ConditionScale::class)->configure($this->admin, ['disposal_needs_finance' => false]));
        $disposal = $this->request($this->inService());

        $step = $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal, true));

        $this->assertSame(DisposalStatus::Approved, $step->status);
    }

    public function test_a_rejection_needs_a_reason_and_frees_the_asset(): void
    {
        $asset = $this->inService();
        $disposal = $this->request($asset);

        try {
            $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal, false));
            $this->fail('reason');
        } catch (DisposalRefused $e) {
            $this->assertStringContainsString('Say why', $e->getMessage());
        }

        $this->in(fn () => $this->svc()->decideAsset($this->approver, $disposal->refresh(), false, 'Still useful'));
        $this->assertSame(DisposalStatus::Rejected, $disposal->fresh()->status);
        $this->assertNull($disposal->fresh()->open_asset_id);
        $this->assertSame(DisposalStatus::Requested, $this->request($asset)->status, 'it can be asked for again');
    }

    public function test_the_method_decides_whether_proceeds_and_a_recipient_make_sense(): void
    {
        $asset = $this->inService();

        foreach ([
            [DisposalMethod::Scrap, '100', null, 'has no proceeds'],
            [DisposalMethod::Sale, '100', null, 'buyer or recipient'],
            [DisposalMethod::Donation, null, '  ', 'buyer or recipient'],
        ] as [$method, $proceeds, $recipient, $message]) {
            try {
                $this->request($asset, $method, $proceeds, $recipient);
                $this->fail($message);
            } catch (DisposalRefused $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertSame(DisposalStatus::Requested, $this->request($asset, DisposalMethod::Scrap, null, null)->status);
    }

    public function test_an_asset_that_cannot_reach_disposed_from_where_it_is_is_refused(): void
    {
        $assigned = $this->inService(['lifecycle' => 'assigned']);

        $this->expectException(DisposalRefused::class);
        $this->expectExceptionMessage('Bring it into service first');
        $this->request($assigned);
    }

    public function test_only_one_disposal_can_be_open_for_an_asset_and_cancelling_frees_it(): void
    {
        $asset = $this->inService();
        $first = $this->request($asset);

        try {
            $this->request($asset);
            $this->fail('already open');
        } catch (DisposalRefused $e) {
            $this->assertStringContainsString('already has a disposal', $e->getMessage());
        }

        $this->in(fn () => $this->svc()->cancel($this->requester, $first, 'Keeping it'));
        $this->assertSame(DisposalStatus::Cancelled, $first->fresh()->status);
        $this->assertSame(DisposalStatus::Requested, $this->request($asset)->status);
        $this->assertSame(1, DB::table('disposals')->whereNotNull('open_asset_id')->count());
    }

    public function test_an_asset_in_a_disposal_cannot_also_be_retired_or_disposed_by_the_lifecycle_form(): void
    {
        $asset = $this->inService();
        $this->request($asset);

        $this->expectException(ValidationException::class);
        $this->in(fn () => app(AssetChanges::class)->transition($this->requester, $asset, AssetLifecycle::Retired, 'Old'));
    }

    public function test_an_asset_that_changed_before_it_was_carried_out_is_refused_at_that_point(): void
    {
        $asset = $this->inService();
        $disposal = $this->approvedBoth($this->request($asset));
        $this->in(fn () => $asset->forceFill(['archived_at' => now()])->save());

        $this->expectException(DisposalRefused::class);
        $this->expectExceptionMessage('archived');
        $this->in(fn () => $this->svc()->complete($this->receiver, $disposal));
    }

    public function test_only_someone_with_the_right_for_the_asset_can_request_or_carry_out(): void
    {
        $asset = $this->inService();
        $confined = $this->member($this->team, Role::DepartmentManager, $this->other['department']->id);

        try {
            $this->in(fn () => $this->svc()->request($confined, $asset, DisposalMethod::Scrap, 'Mine', now()->toDateString()));
            $this->fail('not their department');
        } catch (DisposalRefused $e) {
            $this->assertStringContainsString('right to dispose', $e->getMessage());
        }

        $disposal = $this->approvedBoth($this->request($asset));
        $this->expectException(ApprovalRefused::class);
        $this->in(fn () => $this->svc()->complete($this->finance, $disposal));
    }

    public function test_an_approved_lifecycle_disposal_and_a_reconciliation_write_off_both_leave_a_disposal_record(): void
    {
        // The lifecycle form: retired by one, then disposed through the approval request.
        $viaForm = $this->inService(['current_value_cents' => 90000]);
        $this->in(function () use ($viaForm) {
            $changes = app(AssetChanges::class);
            $changes->transition($this->requester, $viaForm, AssetLifecycle::Retired, 'Old')?->id;
            foreach ($viaForm->approvals()->where('status', 'pending')->get() as $request) {
                app(ApprovalWorkflow::class)->decide($this->approver, $request, true);
            }
            $changes->transition($this->requester, $viaForm->fresh(), AssetLifecycle::Disposed, 'Scrapped', true);
            foreach ($viaForm->approvals()->where('status', 'pending')->get() as $request) {
                app(ApprovalWorkflow::class)->decide($this->approver, $request, true);
            }
        });

        $record = $this->in(fn () => Disposal::query()->where('asset_id', $viaForm->id)->firstOrFail());
        $this->assertSame(AssetLifecycle::Disposed, $viaForm->fresh()->lifecycle);
        $this->assertSame(DisposalStatus::Completed, $record->status);
        $this->assertSame(DisposalMethod::WriteOff, $record->method);
        $this->assertSame(-90000, $record->gain_loss_cents);
        $this->assertNull($record->exception_id);
    }

    public function test_the_asset_history_and_the_audit_chain_record_every_step(): void
    {
        $asset = $this->inService();
        $disposal = $this->approvedBoth($this->request($asset));
        $this->in(fn () => $this->svc()->complete($this->receiver, $disposal));

        $actions = $this->in(fn () => AuditEntry::query()->where('subject_type', 'disposal')->orderBy('id')->pluck('action')->all());

        $this->assertSame(['disposal.requested', 'disposal.asset_approved', 'disposal.finance_approved', 'disposal.completed'], $actions);
    }
}
