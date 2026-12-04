<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A preventive maintenance plan: do this to this asset (or every asset of this category) every N days.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $name
 * @property int|null $asset_id
 * @property int|null $asset_category_id
 * @property int $interval_days
 * @property Carbon|null $last_done_on
 * @property Carbon $next_due_on
 * @property bool $active
 */
class MaintenancePlan extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['last_done_on' => 'date:Y-m-d', 'next_due_on' => 'date:Y-m-d', 'active' => 'boolean'];
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return BelongsTo<AssetCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }
}
