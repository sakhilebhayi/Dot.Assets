<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MovementItemStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One asset in a movement, with where it was when the request was made (so the page shows "from" even after the register has moved on).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $movement_id
 * @property int $asset_id
 * @property int|null $open_asset_id
 * @property int|null $from_department_id
 * @property int|null $from_cost_centre_id
 * @property int|null $from_location_id
 * @property int|null $from_custodian_id
 * @property MovementItemStatus $status
 * @property Carbon|null $scanned_at
 * @property int|null $scanned_by
 * @property string|null $outcome_note
 */
class MovementItem extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['status' => MovementItemStatus::class, 'scanned_at' => 'datetime'];
    }

    /** @return BelongsTo<Movement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(Movement::class);
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function fromDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'from_department_id');
    }

    /** @return BelongsTo<CostCentre, $this> */
    public function fromCostCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class, 'from_cost_centre_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    /** @return BelongsTo<Custodian, $this> */
    public function fromCustodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class, 'from_custodian_id');
    }
}
