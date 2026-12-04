<?php

declare(strict_types=1);

namespace App\Services\Movement;

use App\Enums\AssetLifecycle;
use App\Enums\MovementItemStatus;
use App\Enums\MovementStatus;
use App\Enums\Permission;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Disposal;
use App\Models\Location;
use App\Models\Movement;
use App\Models\MovementItem;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Register\AssetChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Controlled movement of assets (spec section 16): request, validate, approval by someone else, move, scan at the other end, confirm, update the register, audit.
 *
 *   - Nothing in the register changes until the move is confirmed at the other end; then each asset that was scanned there takes the new department, cost centre,
 *     location and custodian through AssetChanges (one transaction, one history row per field and one audit entry per asset).
 *   - An asset is in at most one open movement or disposal (the unique open_asset_id, checked here for a readable message and by the database for the race).
 *   - The person who requests never approves (ApprovalGuard); an approver must be allowed to approve for every asset in the movement.
 *   - A custodian who signs in is the only person who can acknowledge arrival; for one who does not, a holder of movements.receive acknowledges on their behalf.
 *   - A line whose asset changed since the request (moved, re-assigned, archived, disposed) is skipped with a note, never overwritten.
 */
class Movements
{
    public const MAX_ASSETS = 200;

    /** @var list<string> */
    private const DESTINATION = ['department_id', 'cost_centre_id', 'location_id', 'custodian_id'];

    public function __construct(
        private readonly AuditLog $audit,
        private readonly AssetChanges $changes,
        private readonly ApprovalGuard $guard,
        private readonly AccessResolver $access,
    ) {}

    /**
     * @param  list<int>  $assetIds
     * @param  array{department_id?: int|null, cost_centre_id?: int|null, location_id?: int|null, custodian_id?: int|null}  $to
     *
     * @throws MovementRefused
     */
    public function request(User $actor, array $assetIds, array $to, string $reason, string $plannedOn, ?string $expectedArrivalOn = null, string $source = 'web'): Movement
    {
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        $to = array_map(fn ($v) => blank($v) ? null : (int) $v, array_intersect_key($to, array_flip(self::DESTINATION)));

        if ($assetIds === []) {
            throw new MovementRefused('Choose at least one asset to move.');
        }

        if (count($assetIds) > self::MAX_ASSETS) {
            throw new MovementRefused('One movement can hold at most '.self::MAX_ASSETS.' assets. Split it into two.');
        }

        if (array_filter($to, fn ($v) => $v !== null) === []) {
            throw new MovementRefused('Say where the assets are going: a department, a cost centre, a location or a custodian.');
        }

        if (blank(trim($reason))) {
            throw new MovementRefused('Say why the assets are moving.');
        }

        $planned = $this->date($plannedOn, 'The planned date');
        $arrival = $expectedArrivalOn !== null && $expectedArrivalOn !== '' ? $this->date($expectedArrivalOn, 'The expected arrival') : null;

        if ($arrival !== null && $arrival->lt($planned)) {
            throw new MovementRefused('The expected arrival cannot be before the day the assets leave.');
        }

        $this->assertDestination($to);

        return DB::transaction(function () use ($actor, $assetIds, $to, $reason, $planned, $arrival, $source): Movement {
            /** @var Collection<int, Asset> $assets */
            $assets = Asset::query()->whereIn('id', $assetIds)->orderBy('id')->lockForUpdate()->get();
            $problems = [];

            foreach ($assetIds as $id) {
                if (! $assets->contains('id', $id)) {
                    $problems['#'.$id] = 'It is not in the register.';
                }
            }

            foreach ($assets as $asset) {
                if ($why = $this->cannotMove($actor, $asset, $to)) {
                    $problems[$asset->asset_number] = $why;
                }
            }

            if ($problems !== []) {
                throw new MovementRefused(count($problems) === 1 ? 'One asset cannot be moved.' : count($problems).' assets cannot be moved.', $problems);
            }

            $movement = Movement::query()->create(array_merge([
                'reference' => $this->nextReference(), 'status' => MovementStatus::Requested, 'reason' => trim($reason), 'planned_on' => $planned->toDateString(),
                'expected_arrival_on' => $arrival?->toDateString(), 'requested_by' => $actor->getKey(),
            ], ['to_department_id' => $to['department_id'] ?? null, 'to_cost_centre_id' => $to['cost_centre_id'] ?? null, 'to_location_id' => $to['location_id'] ?? null, 'to_custodian_id' => $to['custodian_id'] ?? null]));

            foreach ($assets as $asset) {
                MovementItem::query()->create([
                    'movement_id' => $movement->getKey(), 'asset_id' => $asset->getKey(), 'open_asset_id' => $asset->getKey(), 'status' => MovementItemStatus::Pending,
                    'from_department_id' => $asset->department_id, 'from_cost_centre_id' => $asset->cost_centre_id, 'from_location_id' => $asset->location_id, 'from_custodian_id' => $asset->custodian_id,
                ]);
            }

            $this->audit->record('movement.requested', [
                'subject' => $movement, 'actor' => $actor, 'source' => $source, 'reason' => $reason, 'approval_status' => 'pending',
                'after' => ['reference' => $movement->reference, 'assets' => $assets->pluck('asset_number')->all(), 'to' => array_filter($to, fn ($v) => $v !== null), 'planned_on' => $planned->toDateString()],
            ]);

            return $movement;
        });
    }

    /** @throws MovementRefused|ApprovalRefused */
    public function decide(User $decider, Movement $movement, bool $approve, ?string $note = null, string $source = 'web'): Movement
    {
        return DB::transaction(function () use ($decider, $movement, $approve, $note, $source): Movement {
            $movement = $this->locked($movement);
            $this->assertStatus($movement, $approve ? MovementStatus::Approved : MovementStatus::Rejected);
            $this->guard->assertDifferentPeople($movement->requested_by, $decider->getKey(), 'movement request');

            foreach ($this->assetsOf($movement) as $asset) {
                if (! $this->access->canOn($decider, Permission::MovementsApprove, $asset)) {
                    throw new ApprovalRefused('You do not have the right to approve the movement of '.$asset->asset_number.'.');
                }
            }

            if (! $approve && blank($note)) {
                throw new MovementRefused('Say why you are rejecting it.');
            }

            $movement->forceFill([
                'status' => $approve ? MovementStatus::Approved : MovementStatus::Rejected, 'decided_by' => $decider->getKey(), 'decided_at' => now(),
                'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            ])->save();

            if (! $approve) {
                $this->release($movement);
            }

            $this->audit->record($approve ? 'movement.approved' : 'movement.rejected', [
                'subject' => $movement, 'actor' => $decider, 'source' => $source, 'reason' => $note, 'approval_status' => $approve ? 'approved' : 'rejected',
                'after' => ['reference' => $movement->reference],
            ]);

            return $movement;
        });
    }

    /** The assets have left (spec: MOVE). Sets the day they are expected, which is what overdue is measured from. @throws MovementRefused */
    public function dispatch(User $actor, Movement $movement, ?string $expectedArrivalOn = null, string $source = 'web'): Movement
    {
        return DB::transaction(function () use ($actor, $movement, $expectedArrivalOn, $source): Movement {
            $movement = $this->locked($movement);
            $this->assertStatus($movement, MovementStatus::InTransit);

            $arrival = $expectedArrivalOn !== null && $expectedArrivalOn !== '' ? $this->date($expectedArrivalOn, 'The expected arrival') : $movement->expected_arrival_on;

            if ($arrival === null) {
                throw new MovementRefused('Say the day the assets are expected to arrive.');
            }

            if ($arrival->lt($movement->planned_on)) {
                throw new MovementRefused('The expected arrival cannot be before the day the assets leave.');
            }

            $movement->forceFill(['status' => MovementStatus::InTransit, 'dispatched_by' => $actor->getKey(), 'dispatched_at' => now(), 'expected_arrival_on' => $arrival->toDateString()])->save();

            $this->audit->record('movement.dispatched', ['subject' => $movement, 'actor' => $actor, 'source' => $source, 'after' => ['reference' => $movement->reference, 'expected_arrival_on' => $arrival->toDateString()]]);

            return $movement;
        });
    }

    /**
     * Scan one asset at the other end (SCAN, CONFIRM NEW LOCATION). The code may be the asset number, the barcode or the RFID tag. Scanning again changes nothing.
     *
     * @throws MovementRefused
     */
    public function scan(User $actor, Movement $movement, string $code, string $source = 'web'): MovementItem
    {
        return DB::transaction(function () use ($actor, $movement, $code, $source): MovementItem {
            $movement = $this->locked($movement);

            if ($movement->status !== MovementStatus::InTransit) {
                throw new MovementRefused('Assets are scanned in once the movement has been sent off, and before it is completed.');
            }

            $code = trim($code);

            if ($code === '') {
                throw new MovementRefused('Scan or type an asset number, barcode or RFID tag.');
            }

            $key = mb_strtolower($code);
            $item = MovementItem::query()->where('movement_id', $movement->getKey())
                ->whereIn('asset_id', Asset::query()->where(fn (Builder $q) => $q->whereRaw('lower(asset_number) = ?', [$key])->orWhereRaw('lower(barcode) = ?', [$key])->orWhereRaw('lower(rfid_tag) = ?', [$key]))->select('id'))
                ->first();

            if ($item === null) {
                throw new MovementRefused("{$code} is not one of the assets in {$movement->reference}.");
            }

            if ($item->status === MovementItemStatus::Pending) {
                $item->forceFill(['status' => MovementItemStatus::Received, 'scanned_at' => now(), 'scanned_by' => $actor->getKey()])->save();
                $this->audit->record('movement.item.received', ['subject' => $movement, 'actor' => $actor, 'source' => $source, 'after' => ['reference' => $movement->reference, 'asset_id' => $item->asset_id]]);
            }

            return $item;
        });
    }

    /**
     * Confirm the move: every asset that was scanned takes its new place in the register; the others are marked not received.
     *
     * @return array{applied: int, skipped: int, not_received: int}
     *
     * @throws MovementRefused
     */
    public function complete(User $actor, Movement $movement, string $source = 'web'): array
    {
        return DB::transaction(function () use ($actor, $movement, $source): array {
            $movement = $this->locked($movement);
            $this->assertStatus($movement, MovementStatus::Completed);

            $items = MovementItem::query()->where('movement_id', $movement->getKey())->orderBy('id')->get();

            if (! $items->contains(fn (MovementItem $i) => $i->status === MovementItemStatus::Received)) {
                throw new MovementRefused('Scan at least one asset at the other end before confirming the move.');
            }

            $requester = User::query()->findOrFail($movement->requested_by);
            $to = array_filter([
                'department_id' => $movement->to_department_id, 'cost_centre_id' => $movement->to_cost_centre_id,
                'location_id' => $movement->to_location_id, 'custodian_id' => $movement->to_custodian_id,
            ], fn ($v) => $v !== null);
            $counts = ['applied' => 0, 'skipped' => 0, 'not_received' => 0];

            foreach ($items as $item) {
                if ($item->status !== MovementItemStatus::Received) {
                    $item->forceFill(['status' => MovementItemStatus::NotReceived, 'open_asset_id' => null, 'outcome_note' => 'It was not scanned at the other end.'])->save();
                    $counts['not_received']++;

                    continue;
                }

                $asset = Asset::query()->whereKey($item->asset_id)->lockForUpdate()->first();
                $why = $asset === null ? 'The asset is gone.' : $this->changedSince($item, $asset);

                if ($why !== null) {
                    $item->forceFill(['status' => MovementItemStatus::Skipped, 'open_asset_id' => null, 'outcome_note' => $why])->save();
                    $counts['skipped']++;

                    continue;
                }

                /** @var Asset $asset */
                $fields = array_filter($to, fn ($v, $k) => $asset->getAttribute($k) !== $v, ARRAY_FILTER_USE_BOTH);

                if ($fields !== []) {
                    $this->changes->apply($asset, $fields, $requester, 'movement:'.$movement->reference, $movement->reason, 'approved', null, 'asset.moved', $actor);
                }

                $item->forceFill(['status' => MovementItemStatus::Applied, 'open_asset_id' => null])->save();
                $counts['applied']++;
            }

            $onBehalf = $movement->to_custodian_id !== null && Custodian::query()->whereKey($movement->to_custodian_id)->value('user_id') === null;

            $movement->forceFill([
                'status' => MovementStatus::Completed, 'received_by' => $actor->getKey(), 'received_at' => now(), 'received_on_behalf' => $onBehalf, 'closed_by' => $actor->getKey(), 'closed_at' => now(),
            ])->save();

            $this->audit->record('movement.completed', ['subject' => $movement, 'actor' => $actor, 'source' => $source, 'after' => ['reference' => $movement->reference] + $counts]);

            return $counts;
        });
    }

    /** @throws MovementRefused */
    public function cancel(User $actor, Movement $movement, string $note, string $source = 'web'): Movement
    {
        return DB::transaction(function () use ($actor, $movement, $note, $source): Movement {
            $movement = $this->locked($movement);
            $this->assertStatus($movement, MovementStatus::Cancelled);

            if (blank(trim($note))) {
                throw new MovementRefused('Say why the movement is being cancelled.');
            }

            $movement->forceFill(['status' => MovementStatus::Cancelled, 'closed_by' => $actor->getKey(), 'closed_at' => now(), 'close_note' => mb_substr(trim($note), 0, 500)])->save();
            $this->release($movement);

            $this->audit->record('movement.cancelled', ['subject' => $movement, 'actor' => $actor, 'source' => $source, 'reason' => $note, 'after' => ['reference' => $movement->reference]]);

            return $movement;
        });
    }

    /**
     * Movements on the way that should have arrived before today.
     *
     * @return Builder<Movement>
     */
    public function overdue(?Carbon $today = null): Builder
    {
        return Movement::query()->where('status', MovementStatus::InTransit->value)->whereNotNull('expected_arrival_on')->where('expected_arrival_on', '<', ($today ?? Carbon::today())->toDateString());
    }

    /**
     * Movements this person may see: every one for a role that covers the whole company, otherwise those whose assets ALL sit inside what the role covers (the
     * same rule support calls and changes use; a movement that also moves another department's assets would show them).
     *
     * @return Builder<Movement>
     */
    public function visibleTo(User $user): Builder
    {
        // A person who sees every asset sees every movement (a movement always has at least one asset): no need to ask the database to match them all.
        if ($this->access->canAcrossOrganisation($user, Permission::MovementsView)) {
            return Movement::query();
        }

        return $this->access->limitLinkedRecords(Movement::query(), $user, Permission::MovementsView, 'movement_items', 'movement_id');
    }

    /** @return Collection<int, Asset> */
    public function assetsOf(Movement $movement): Collection
    {
        return Asset::query()->whereIn('id', MovementItem::query()->where('movement_id', $movement->getKey())->select('asset_id'))->get();
    }

    /** May this person acknowledge arrival? The custodian who signs in is the only one who can; otherwise a holder of the permission, for every asset. */
    public function mayReceive(User $user, Movement $movement): bool
    {
        if ($movement->to_custodian_id !== null) {
            $linked = Custodian::query()->whereKey($movement->to_custodian_id)->value('user_id');

            if ($linked !== null && (int) $linked !== (int) $user->getKey()) {
                return false;
            }
        }

        return $this->assetsOf($movement)->every(fn (Asset $a) => $this->access->canOn($user, Permission::MovementsReceive, $a));
    }

    /** @param  array<string, int|null>  $to */
    private function cannotMove(User $actor, Asset $asset, array $to): ?string
    {
        if (! $this->access->canOn($actor, Permission::MovementsRequest, $asset)) {
            return 'You do not have the right to move it.';
        }

        if ($asset->isArchived() || $asset->pending_approval) {
            return 'It is archived or not yet approved.';
        }

        if (in_array($asset->lifecycle, [AssetLifecycle::Retired, AssetLifecycle::Disposed], true)) {
            return "It is {$asset->lifecycle->label()}.";
        }

        if (MovementItem::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists()) {
            return 'It is already in another movement that has not finished.';
        }

        if (Disposal::query()->where('asset_id', $asset->getKey())->whereNotNull('open_asset_id')->exists()) {
            return 'It has a disposal in progress.';
        }

        $same = array_filter($to, fn ($v) => $v !== null);

        if ($same !== [] && collect($same)->every(fn ($v, $k) => $asset->getAttribute($k) === $v)) {
            return 'It is already there.';
        }

        return null;
    }

    private function changedSince(MovementItem $item, Asset $asset): ?string
    {
        if ($asset->isArchived() || $asset->lifecycle->isFinal()) {
            return 'The asset has been archived or disposed of since the request.';
        }

        if ($asset->department_id !== $item->from_department_id || $asset->cost_centre_id !== $item->from_cost_centre_id || $asset->location_id !== $item->from_location_id || $asset->custodian_id !== $item->from_custodian_id) {
            return 'The register changed for this asset since the request, so the move was not applied.';
        }

        return null;
    }

    /** @param  array<string, int|null>  $to */
    private function assertDestination(array $to): void
    {
        $checks = [
            'department_id' => [Department::class, 'department'], 'cost_centre_id' => [CostCentre::class, 'cost centre'],
            'location_id' => [Location::class, 'location'], 'custodian_id' => [Custodian::class, 'custodian'],
        ];

        foreach ($checks as $field => [$model, $label]) {
            if (($to[$field] ?? null) !== null && ! $model::query()->whereKey($to[$field])->whereNull('archived_at')->exists()) {
                throw new MovementRefused("That {$label} does not exist or has been archived.");
            }
        }
    }

    private function assertStatus(Movement $movement, MovementStatus $to): void
    {
        if (! $movement->status->canMoveTo($to)) {
            throw new MovementRefused("This movement is {$movement->status->label()}, so it cannot be ".match ($to) {
                MovementStatus::Approved => 'approved',
                MovementStatus::Rejected => 'rejected',
                MovementStatus::InTransit => 'sent off',
                MovementStatus::Completed => 'completed',
                MovementStatus::Cancelled => 'cancelled',
                default => 'changed',
            }.' now.');
        }
    }

    private function release(Movement $movement): void
    {
        MovementItem::query()->where('movement_id', $movement->getKey())->update(['open_asset_id' => null, 'updated_at' => now()]);
    }

    private function locked(Movement $movement): Movement
    {
        return Movement::query()->whereKey($movement->getKey())->lockForUpdate()->firstOrFail();
    }

    private function date(string $value, string $what): Carbon
    {
        try {
            return Carbon::createFromFormat('!Y-m-d', $value) ?: throw new MovementRefused("{$what} is not a date.");
        } catch (\Throwable) {
            throw new MovementRefused("{$what} is not a date.");
        }
    }

    private function nextReference(): string
    {
        $next = Movement::query()->count() + 1;

        while (Movement::query()->where('reference', sprintf('MV-%06d', $next))->exists()) {
            $next++;
        }

        return sprintf('MV-%06d', $next);
    }
}
