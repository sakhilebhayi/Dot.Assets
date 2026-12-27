<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;

/** The choices the register forms and filters offer, all inside the current organisation, archived ones left out, bounded. */
final class RegisterOptions
{
    private const LIMIT = 1000;

    /** @return array<int, string> */
    public static function departments(): array
    {
        return Department::query()->active()->orderBy('name')->limit(self::LIMIT)->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public static function costCentres(): array
    {
        return CostCentre::query()->active()->orderBy('code')->limit(self::LIMIT)->get()->mapWithKeys(fn (CostCentre $c) => [$c->id => $c->code.' '.$c->name])->all();
    }

    /** @return array<int, string> */
    public static function locations(): array
    {
        $all = Location::query()->active()->orderBy('depth')->orderBy('name')->limit(self::LIMIT)->get()->keyBy('id');
        $label = function (Location $l) use ($all): string {
            $names = [$l->name];
            $guard = 0;

            while ($l->parent_id !== null && $all->has($l->parent_id) && $guard++ < Location::MAX_DEPTH + 1) {
                $l = $all[$l->parent_id];
                array_unshift($names, $l->name);
            }

            return implode(' > ', $names);
        };

        return $all->mapWithKeys(fn (Location $l) => [$l->id => $label($l)])->sort()->all();
    }

    /** @return array<int, string> */
    public static function categories(): array
    {
        return AssetCategory::query()->active()->orderBy('name')->limit(self::LIMIT)->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public static function custodians(): array
    {
        return Custodian::query()->active()->orderBy('name')->limit(self::LIMIT)->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> everything the register form and filters offer */
    public static function forForms(): array
    {
        return [
            'categories' => self::categories(), 'departments' => self::departments(), 'costCentres' => self::costCentres(), 'locations' => self::locations(), 'custodians' => self::custodians(),
            'lifecycles' => AssetLifecycle::cases(), 'statuses' => AssetStatus::cases(), 'conditions' => AssetCondition::cases(), 'ownerships' => AssetOwnership::cases(),
        ];
    }
}
