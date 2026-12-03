<?php

namespace Tests\Feature\Movement;

use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Enums\MovementItemStatus;
use App\Enums\MovementStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\AuditEntry;
use App\Models\Movement;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Disposal\DisposalRefused;
use App\Services\Disposal\Disposals;
use App\Services\Movement\MovementRefused;
use App\Services\Movement\Movements;
use App\Services\Register\AssetChanges;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

class MovementFlowTest extends TestCase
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
        Carbon::setTestNow();
        $this->tearDownLife();
        parent::tearDown();
    }

    private function svc(): Movements
    {
        return app(Movements::class);
    }

    /** @param list<Asset> $assets */
    private function request(array $assets, ?array $to = null): Movement
    {
        $to ??= ['location_id' => $this->other['location']->id, 'custodian_id' => $this->other['custodian']->id];

        return $this->in(fn () => $this->svc()->request($this->requester, array_map(fn (Asset $a) => $a->id, $assets), $to, 'Moving to the depot', now()->toDateString()));
    }

    private function approved(array $assets): Movement
    {
        $movement = $this->request($assets);

        return $this->in(fn () => $this->svc()->decide($this->approver, $movement, true));
    }

    private function inTransit(array $assets): Movement
    {
        $movement = $this->approved($assets);

        return $this->in(fn () => $this->svc()->dispatch($this->requester, $movement, now()->addDays(2)->toDateString()));
    }

    public function test_the_allowed_moves_between_states_are_pinned(): void
    {
        $actual = [];

        foreach (MovementStatus::cases() as $s) {
            $actual[$s->value] = array_map(fn (MovementStatus $n) => $n->value, $s->next());
        }

        $this->assertSame([
            'requested' => ['approved', 'rejected', 'cancelled'], 'approved' => ['in_transit', 'cancelled'], 'in_transit' => ['completed', 'cancelled'],
            'completed' => [], 'rejected' => [], 'cancelled' => [],
        ], $actual);
    }

    public function test_the_register_does_not_change_until_the_move_is_confirmed_at_the_other_end(): void
    {
        $asset = $this->inService();
        $movement = $this->inTransit([$asset]);

        $this->assertSame($this->structure['location']->id, $asset->fresh()->location_id, 'sent off, but not yet arrived');

        $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $asset->asset_number));
        $this->assertSame($this->structure['location']->id, $asset->fresh()->location_id, 'scanned, but not yet confirmed');

        $counts = $this->in(fn () => $this->svc()->complete($this->receiver, $movement));

        $this->assertSame(['applied' => 1, 'skipped' => 0, 'not_received' => 0], $counts);
        $fresh = $asset->fresh();
        $this->assertSame($this->other['location']->id, $fresh->location_id);
        $this->assertSame($this->other['custodian']->id, $fresh->custodian_id);
        $this->assertSame($this->structure['location']->id, $fresh->previous_location_id);
        $this->assertSame($this->structure['department']->id, $fresh->department_id, 'what the request left out stays');
        $this->assertSame(MovementStatus::Completed, $movement->fresh()->status);
    }

    public function test_every_changed_field_leaves_a_history_row_and_the_audit_chain_names_who_did_what(): void
    {
        $asset = $this->inService();
        $movement = $this->inTransit([$asset]);
        $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $asset->barcode));
        $this->in(fn () => $this->svc()->complete($this->receiver, $movement));

        $rows = $this->in(fn () => AssetChange::query()->where('asset_id', $asset->id)->where('source', 'movement:'.$movement->reference)->orderBy('id')->get());
        $this->assertEqualsCanonicalizing(['location_id', 'custodian_id'], $rows->pluck('field')->all());
        $this->assertSame((string) $this->structure['location']->id, $rows->firstWhere('field', 'location_id')->previous_value);
        $this->assertSame((string) $this->other['location']->id, $rows->firstWhere('field', 'location_id')->new_value);
        $this->assertSame($this->requester->id, $rows->first()->user_id);
        $this->assertSame('approved', $rows->first()->approval_status);

        $actions = $this->in(fn () => AuditEntry::query()->where('subject_type', 'movement')->orderBy('id')->pluck('action')->all());
        $this->assertSame(['movement.requested', 'movement.approved', 'movement.dispatched', 'movement.item.received', 'movement.completed'], $actions);
        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
    }

    public function test_the_person_who_asks_cannot_approve_and_an_approver_needs_the_right(): void
    {
        $asset = $this->inService();
        $movement = $this->request([$asset]);

        try {
            $this->in(fn () => $this->svc()->decide($this->requester, $movement, true));
            $this->fail('the requester must not approve');
        } catch (ApprovalRefused $e) {
            $this->assertStringContainsString('your own', $e->getMessage());
        }

        $this->expectException(ApprovalRefused::class);
        $this->in(fn () => $this->svc()->decide($this->auditor, $movement, true));
    }

    public function test_a_movement_needs_a_destination_a_reason_and_assets(): void
    {
        $asset = $this->inService();

        foreach ([
            [[], ['location_id' => $this->other['location']->id], 'Why', 'Choose at least one asset'],
            [[$asset->id], [], 'Why', 'Say where the assets are going'],
            [[$asset->id], ['location_id' => $this->other['location']->id], '  ', 'Say why'],
        ] as [$ids, $to, $why, $message]) {
            try {
                $this->in(fn () => $this->svc()->request($this->requester, $ids, $to, $why, now()->toDateString()));
                $this->fail("expected: {$message}");
            } catch (MovementRefused $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_bulk_requests_apply_the_same_guards_to_every_asset_and_name_the_ones_that_stop_it(): void
    {
        $fine = $this->inService();
        $there = $this->inService(['location_id' => $this->other['location']->id]);
        $busy = $this->inService();
        $this->request([$busy]);

        try {
            $this->request([$fine, $there, $busy], ['location_id' => $this->other['location']->id]);
            $this->fail('two of the three cannot move');
        } catch (MovementRefused $e) {
            $this->assertSame([$there->asset_number => 'It is already there.', $busy->asset_number => 'It is already in another movement that has not finished.'], $e->assets);
        }

        $this->assertSame(1, $this->in(fn () => Movement::query()->count()), 'nothing was made for the asset that could move');
    }

    public function test_one_asset_cannot_be_in_two_open_movements_even_when_the_check_is_raced(): void
    {
        $asset = $this->inService();
        $this->request([$asset]);

        $this->expectException(QueryException::class);

        // The service refuses with a message; this goes round it, the way a second request landing at the same moment would.
        DB::table('movement_items')->insert([
            'organisation_id' => $this->team->id, 'movement_id' => $this->in(fn () => Movement::query()->value('id')), 'asset_id' => $asset->id + 0, 'open_asset_id' => $asset->id,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_cancelling_or_rejecting_frees_the_assets_to_move_again(): void
    {
        $asset = $this->inService();
        $first = $this->request([$asset]);
        $this->in(fn () => $this->svc()->decide($this->approver, $first, false, 'Not now'));
        $this->assertSame(MovementStatus::Rejected, $first->fresh()->status);

        $second = $this->request([$asset]);
        $this->in(fn () => $this->svc()->cancel($this->requester, $second, 'Changed my mind'));
        $this->assertSame(MovementStatus::Cancelled, $second->fresh()->status);

        $third = $this->request([$asset]);
        $this->assertSame(MovementStatus::Requested, $third->status);
    }

    public function test_a_rejection_needs_a_reason(): void
    {
        $movement = $this->request([$this->inService()]);

        $this->expectException(MovementRefused::class);
        $this->in(fn () => $this->svc()->decide($this->approver, $movement, false));
    }

    public function test_bulk_completion_applies_what_arrived_skips_what_changed_and_marks_what_did_not_come(): void
    {
        [$arrived, $changed, $missing] = [$this->inService(), $this->inService(), $this->inService()];
        $movement = $this->inTransit([$arrived, $changed, $missing]);

        // The register moves one of them on while it is in transit (another route, an edit by a manager).
        $this->in(fn () => app(AssetChanges::class)->apply($changed, ['location_id' => $this->structure['location']->id, 'custodian_id' => $this->other['custodian']->id], $this->admin, 'web', 'Corrected', null, null, 'asset.updated'));
        $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $arrived->asset_number));
        $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $changed->asset_number));

        $counts = $this->in(fn () => $this->svc()->complete($this->receiver, $movement));

        $this->assertSame(['applied' => 1, 'skipped' => 1, 'not_received' => 1], $counts);
        $items = $this->in(fn () => $movement->items()->get()->keyBy('asset_id'));
        $this->assertSame(MovementItemStatus::Applied, $items[$arrived->id]->status);
        $this->assertSame(MovementItemStatus::Skipped, $items[$changed->id]->status);
        $this->assertStringContainsString('changed', $items[$changed->id]->outcome_note);
        $this->assertSame(MovementItemStatus::NotReceived, $items[$missing->id]->status);
        $this->assertSame($this->structure['location']->id, $missing->fresh()->location_id, 'what did not arrive stays where the register says');
        $this->assertSame($this->other['location']->id, $arrived->fresh()->location_id);
        $this->assertSame(0, DB::table('movement_items')->whereNotNull('open_asset_id')->count(), 'all three are free again');
    }

    public function test_at_least_one_asset_has_to_be_scanned_before_the_move_is_confirmed(): void
    {
        $movement = $this->inTransit([$this->inService()]);

        $this->expectException(MovementRefused::class);
        $this->expectExceptionMessage('Scan at least one');
        $this->in(fn () => $this->svc()->complete($this->receiver, $movement));
    }

    public function test_scanning_an_asset_that_is_not_in_the_movement_is_refused_and_scanning_twice_changes_nothing(): void
    {
        [$a, $b] = [$this->inService(), $this->inService()];
        $movement = $this->inTransit([$a]);

        try {
            $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $b->asset_number));
            $this->fail('not part of it');
        } catch (MovementRefused $e) {
            $this->assertStringContainsString('is not one of the assets', $e->getMessage());
        }

        $first = $this->in(fn () => $this->svc()->scan($this->receiver, $movement, strtoupper($a->asset_number)));
        $again = $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $a->barcode));
        $this->assertSame($first->scanned_at->toDateTimeString(), $again->scanned_at->toDateTimeString());
        $this->assertSame(1, $this->in(fn () => AuditEntry::query()->where('action', 'movement.item.received')->count()));
    }

    public function test_nothing_can_be_scanned_before_it_is_sent_off_or_after_it_is_done(): void
    {
        $asset = $this->inService();
        $movement = $this->approved([$asset]);

        $this->expectException(MovementRefused::class);
        $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $asset->asset_number));
    }

    public function test_a_movement_past_its_expected_day_is_overdue_with_a_frozen_clock(): void
    {
        Carbon::setTestNow('2026-03-10 09:00:00');
        $asset = $this->inService();
        $movement = $this->inTransit([$asset]);

        $this->assertSame('2026-03-12', $movement->fresh()->expected_arrival_on->toDateString());
        $this->assertFalse($movement->fresh()->isOverdue());
        $this->assertSame(0, $this->in(fn () => $this->svc()->overdue()->count()));

        Carbon::setTestNow('2026-03-12 23:59:00');
        $this->assertFalse($movement->fresh()->isOverdue(), 'the day it is expected is not yet late');

        Carbon::setTestNow('2026-03-13 00:01:00');
        $this->assertTrue($movement->fresh()->isOverdue());
        $this->assertSame(1, $this->in(fn () => $this->svc()->overdue()->count()));
        $this->assertSame(0, $this->in(fn () => $this->svc()->overdue(Carbon::parse('2026-03-12'))->count()));

        $this->in(fn () => $this->svc()->cancel($this->requester, $movement, 'Lost in the post'));
        $this->assertSame(0, $this->in(fn () => $this->svc()->overdue()->count()), 'a closed movement is not overdue');
    }

    public function test_dispatch_needs_an_expected_day_that_is_not_before_the_planned_one(): void
    {
        $movement = $this->approved([$this->inService()]);

        try {
            $this->in(fn () => $this->svc()->dispatch($this->requester, $movement));
            $this->fail('a day is needed');
        } catch (MovementRefused $e) {
            $this->assertStringContainsString('expected to arrive', $e->getMessage());
        }

        $this->expectException(MovementRefused::class);
        $this->in(fn () => $this->svc()->dispatch($this->requester, $movement, now()->subDays(3)->toDateString()));
    }

    public function test_a_custodian_who_signs_in_is_the_only_person_who_may_acknowledge_arrival(): void
    {
        $asset = $this->inService();
        $this->in(fn () => $this->other['custodian']->forceFill(['user_id' => $this->finance->id])->save());
        $movement = $this->inTransit([$asset]);

        $this->assertFalse($this->in(fn () => $this->svc()->mayReceive($this->receiver, $movement)), 'someone else with the permission cannot stand in for them');
        $this->assertFalse($this->in(fn () => $this->svc()->mayReceive($this->finance, $movement)), 'and the custodian needs the right too');

        $this->in(fn () => $this->other['custodian']->forceFill(['user_id' => null])->save());
        $this->assertTrue($this->in(fn () => $this->svc()->mayReceive($this->receiver, $movement)), 'a custodian who does not sign in is acknowledged for');
        $this->in(fn () => $this->svc()->scan($this->receiver, $movement, $asset->asset_number));
        $this->in(fn () => $this->svc()->complete($this->receiver, $movement));
        $this->assertTrue($movement->fresh()->received_on_behalf);
    }

    public function test_an_asset_with_a_disposal_under_way_cannot_be_moved_and_the_other_way_round(): void
    {
        $asset = $this->inService();
        $disposal = $this->in(fn () => app(Disposals::class)->request($this->requester, $asset, DisposalMethod::Scrap, 'Beyond repair', now()->toDateString()));

        try {
            $this->request([$asset]);
            $this->fail('a disposal is under way');
        } catch (MovementRefused $e) {
            $this->assertSame('It has a disposal in progress.', $e->assets[$asset->asset_number]);
        }

        $this->in(fn () => app(Disposals::class)->cancel($this->requester, $disposal, 'Not scrapping it'));
        $movement = $this->request([$asset]);

        $this->expectException(DisposalRefused::class);
        $this->in(fn () => app(Disposals::class)->request($this->requester, $asset->fresh(), DisposalMethod::Scrap, 'Beyond repair', now()->toDateString()));
        $this->assertNotNull($movement);
    }

    public function test_a_person_confined_to_a_department_cannot_move_or_approve_for_another(): void
    {
        $asset = $this->inService();
        $confined = $this->member($this->team, Role::DepartmentManager, $this->other['department']->id);

        $this->expectException(MovementRefused::class);
        $this->in(fn () => $this->svc()->request($confined, [$asset->id], ['location_id' => $this->other['location']->id], 'Mine now', now()->toDateString()));
    }

    public function test_a_retired_or_archived_asset_cannot_be_moved(): void
    {
        $asset = $this->inService();
        $this->in(fn () => app(AssetChanges::class)->apply($asset, ['lifecycle' => AssetLifecycle::Retired], $this->admin, 'web', 'Old', null, null, 'asset.lifecycle'));

        try {
            $this->request([$asset->fresh()]);
            $this->fail('retired');
        } catch (MovementRefused $e) {
            $this->assertSame('It is Retired.', $e->assets[$asset->asset_number]);
        }
    }

    public function test_the_movements_one_person_sees_are_only_those_with_an_asset_they_may_see(): void
    {
        $mine = $this->inService();
        $theirs = $this->inService(['department_id' => $this->other['department']->id, 'cost_centre_id' => $this->other['cost_centre']->id]);
        $a = $this->request([$mine]);
        $b = $this->request([$theirs]);
        $confined = $this->member($this->team, Role::DepartmentManager, $this->other['department']->id);

        $seen = $this->in(fn () => $this->svc()->visibleTo($confined)->pluck('id')->all());

        $this->assertSame([$b->id], $seen);
        $this->assertNotContains($a->id, $seen);
    }
}
