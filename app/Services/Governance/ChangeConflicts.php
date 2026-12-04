<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\ChangeStatus;
use App\Models\ChangeRequest;
use Illuminate\Support\Collection;

/**
 * Two changes conflict when their windows overlap and they touch the same asset. A window that ends exactly when another begins does not overlap. Only a change
 * that still holds its window (waiting for approval, approved, scheduled, being carried out) can conflict: a draft, a finished or a cancelled one cannot.
 */
class ChangeConflicts
{
    /** @return Collection<int, ChangeRequest> */
    public function for(ChangeRequest $change): Collection
    {
        if ($change->window_start === null || $change->window_end === null) {
            return new Collection;
        }

        $assetIds = $change->assets()->pluck('assets.id');

        if ($assetIds->isEmpty()) {
            return new Collection;
        }

        $held = array_map(fn (ChangeStatus $s) => $s->value, array_filter(ChangeStatus::cases(), fn (ChangeStatus $s) => $s->holdsWindow()));

        return ChangeRequest::query()->whereKeyNot($change->getKey())->whereIn('status', $held)
            ->where('window_start', '<', $change->window_end)->where('window_end', '>', $change->window_start)
            ->whereHas('assets', fn ($q) => $q->whereIn('assets.id', $assetIds))
            ->with('requester:id,name')->orderBy('window_start')->limit(50)->get();
    }
}
