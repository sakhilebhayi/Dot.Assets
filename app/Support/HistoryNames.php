<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\AssetCategory;
use App\Models\AssetChange;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;
use Illuminate\Support\Collection;

/** The names behind the ids that history rows and approval requests mention, so a row reads "Department: Finance" and not "no. 4". One query per kind. */
final class HistoryNames
{
    /**
     * @param  Collection<int, AssetChange>  $changes
     * @param  Collection<int, ApprovalRequest>  $approvals
     * @return array<string, array<int, string>>
     */
    public static function for(Collection $changes, Collection $approvals): array
    {
        $ids = [];

        foreach ($changes as $change) {
            $ids[$change->field][] = $change->previous_value;
            $ids[$change->field][] = $change->new_value;
        }

        foreach ($approvals as $request) {
            foreach ((array) ($request->payload['fields'] ?? []) as $field => $value) {
                $ids[$field][] = $value;
            }
        }

        $lookup = fn (string $model, string $field): array => $model::query()
            ->whereIn('id', array_values(array_unique(array_map('intval', array_filter($ids[$field] ?? [], 'is_numeric')))))
            ->pluck('name', 'id')->all();

        return [
            'category_id' => $lookup(AssetCategory::class, 'category_id'),
            'department_id' => $lookup(Department::class, 'department_id'),
            'cost_centre_id' => $lookup(CostCentre::class, 'cost_centre_id'),
            'location_id' => $lookup(Location::class, 'location_id'),
            'custodian_id' => $lookup(Custodian::class, 'custodian_id'),
        ];
    }
}
