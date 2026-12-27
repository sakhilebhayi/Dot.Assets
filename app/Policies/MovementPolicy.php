<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\Movement;
use App\Models\MovementItem;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Movement\Movements;
use Illuminate\Database\Eloquent\Collection;

/**
 * A movement is seen by anyone who may see at least one of its assets. Requesting, sending off, cancelling and approving need the permission for EVERY asset in it
 * (a person confined to one department cannot move or approve another department's assets). Who may acknowledge arrival is Movements::mayReceive (the custodian who
 * signs in is the only one who can). Whether the person approving also requested is the ApprovalGuard's rule where the decision is made.
 */
class MovementPolicy
{
    public function __construct(private readonly AccessResolver $access, private readonly Movements $movements) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::MovementsView);
    }

    public function view(User $user, Movement $movement): bool
    {
        // Every asset it carries, so a movement that also carries another department's assets is not opened to a narrowed role (round 4).
        return $this->access->can($user, Permission::MovementsView) && $this->everyAsset($user, $movement, Permission::MovementsView);
    }

    public function create(User $user): bool
    {
        return $this->access->can($user, Permission::MovementsRequest);
    }

    public function dispatch(User $user, Movement $movement): bool
    {
        return $this->everyAsset($user, $movement, Permission::MovementsRequest);
    }

    public function cancel(User $user, Movement $movement): bool
    {
        return $this->everyAsset($user, $movement, Permission::MovementsRequest);
    }

    public function attach(User $user, Movement $movement): bool
    {
        return $this->everyAsset($user, $movement, Permission::MovementsRequest);
    }

    public function decide(User $user, Movement $movement): bool
    {
        return $this->everyAsset($user, $movement, Permission::MovementsApprove);
    }

    public function receive(User $user, Movement $movement): bool
    {
        return $this->movements->mayReceive($user, $movement);
    }

    public function export(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::MovementsExport);
    }

    private function everyAsset(User $user, Movement $movement, Permission $permission): bool
    {
        $assets = $this->assets($movement);

        return $assets->isNotEmpty() && $assets->every(fn (Asset $a) => $this->access->canOn($user, $permission, $a));
    }

    /** @return Collection<int, Asset> */
    private function assets(Movement $movement)
    {
        return Asset::query()->whereIn('id', MovementItem::query()->where('movement_id', $movement->getKey())->select('asset_id'))->get();
    }
}
