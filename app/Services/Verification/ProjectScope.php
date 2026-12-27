<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\AssetLifecycle;
use App\Models\Asset;
use App\Models\Location;
use App\Models\VerificationProject;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which assets a project covers: everything not archived, retired or disposed that sits in its department, its cost centre and (with everything inside it)
 * its location. A project with no restriction covers the whole register. This is the one definition: the download list, the progress counts, the
 * "never scanned" step at closing and the out-of-scope check all use it.
 */
class ProjectScope
{
    /** @return Builder<Asset> */
    public function assets(VerificationProject $project): Builder
    {
        return Asset::query()
            ->forOrganisation($project->organisation_id)
            ->whereNull('archived_at')
            ->whereNotIn('lifecycle', [AssetLifecycle::Retired->value, AssetLifecycle::Disposed->value])
            ->when($project->department_id !== null, fn ($q) => $q->where('department_id', $project->department_id))
            ->when($project->cost_centre_id !== null, fn ($q) => $q->where('cost_centre_id', $project->cost_centre_id))
            ->when($project->location_id !== null, fn ($q) => $q->whereIn('location_id', $this->locationIds($project)));
    }

    public function contains(VerificationProject $project, Asset $asset): bool
    {
        if ($asset->archived_at !== null || in_array($asset->lifecycle, [AssetLifecycle::Retired, AssetLifecycle::Disposed], true)) {
            return false;
        }

        if ($project->department_id !== null && $asset->department_id !== $project->department_id) {
            return false;
        }

        if ($project->cost_centre_id !== null && $asset->cost_centre_id !== $project->cost_centre_id) {
            return false;
        }

        return $project->location_id === null || in_array($asset->location_id, $this->locationIds($project), true);
    }

    /**
     * The project's location and every place inside it (at most Location::MAX_DEPTH levels).
     *
     * @return list<int>
     */
    public function locationIds(VerificationProject $project): array
    {
        if ($project->location_id === null) {
            return [];
        }

        $all = [$project->location_id];
        $frontier = [$project->location_id];

        for ($level = 0; $level < Location::MAX_DEPTH && $frontier !== []; $level++) {
            $frontier = Location::query()->forOrganisation($project->organisation_id)->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $all = array_merge($all, $frontier);
        }

        return array_values(array_unique($all));
    }

    /**
     * The places a scanning session can be pointed at: the project's location and everything inside it, or every active location when it has none.
     *
     * @return list<int>
     */
    public function pickableLocationIds(VerificationProject $project): array
    {
        return $project->location_id === null
            ? Location::query()->forOrganisation($project->organisation_id)->whereNull('archived_at')->pluck('id')->map(fn ($id) => (int) $id)->all()
            : $this->locationIds($project);
    }
}
