<?php

declare(strict_types=1);

namespace App\Services\Register;

use App\Enums\Permission;
use App\Models\AssetCategory;
use App\Models\MaintenancePlan;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Maintenance\Maintenance;
use App\Support\StarterPacks;
use Illuminate\Support\Facades\DB;

/**
 * Adds a starter pack to the current organisation. Categories go through StructureService and plans through Maintenance, so each
 * row is audited and checked like one typed by hand. Nothing is overwritten: a category code the organisation already holds (in use
 * or archived) is skipped, and so is a plan with the same name on the same category. Plans are added only for a person whose role
 * may plan maintenance across the whole company; their first visit falls one full interval from today, like a plan typed by hand.
 */
class StarterPackService
{
    public function __construct(private readonly StructureService $structure, private readonly Maintenance $maintenance, private readonly AccessResolver $access) {}

    public function canAddPlans(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::MaintenanceManage);
    }

    /**
     * @param  array{categories: list<array<string, mixed>>, plans: list<array<string, mixed>>}  $pack
     * @return array{categories: int, plans: int}
     */
    public function missing(array $pack): array
    {
        $have = AssetCategory::query()->pluck('id', 'code');
        $categories = collect($pack['categories'])->reject(fn ($c) => $have->has($c['code']))->count();
        $plans = collect($pack['plans'])->reject(fn ($p) => $have->has($p['category']) && MaintenancePlan::query()->where('asset_category_id', $have[$p['category']])->where('name', $p['name'])->exists())->count();

        return ['categories' => $categories, 'plans' => $plans];
    }

    /** @return array{categories: int, plans: int} what was added */
    public function apply(User $actor, string $key, bool $withPlans): array
    {
        $pack = StarterPacks::find($key) ?? throw new \InvalidArgumentException('No such starter pack.');
        $withPlans = $withPlans && $this->canAddPlans($actor);

        return DB::transaction(function () use ($actor, $pack, $withPlans): array {
            $added = ['categories' => 0, 'plans' => 0];
            $have = AssetCategory::query()->pluck('id', 'code');

            foreach ($pack['categories'] as $category) {
                if ($have->has($category['code'])) {
                    continue;
                }
                $have[$category['code']] = $this->structure->create($actor, 'categories', $category)->getKey();
                $added['categories']++;
            }

            if (! $withPlans) {
                return $added;
            }

            foreach ($pack['plans'] as $plan) {
                $categoryId = $have[$plan['category']] ?? null;

                if ($categoryId === null || MaintenancePlan::query()->where('asset_category_id', $categoryId)->where('name', $plan['name'])->exists()) {
                    continue;
                }
                $this->maintenance->createPlan($actor, ['name' => $plan['name'], 'asset_category_id' => $categoryId, 'interval_days' => $plan['interval_days'], 'notes' => $plan['notes']]);
                $added['plans']++;
            }

            return $added;
        });
    }
}
