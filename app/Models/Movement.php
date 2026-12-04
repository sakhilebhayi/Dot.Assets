<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MovementStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A request to move one or more assets to a new department, cost centre, location and/or custodian (spec section 16). The register changes only when the
 * move has been confirmed at the other end; until then the assets stay where the register says they are.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property MovementStatus $status
 * @property string $reason
 * @property Carbon $planned_on
 * @property Carbon|null $expected_arrival_on
 * @property int|null $to_department_id
 * @property int|null $to_cost_centre_id
 * @property int|null $to_location_id
 * @property int|null $to_custodian_id
 * @property int $requested_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property int|null $dispatched_by
 * @property Carbon|null $dispatched_at
 * @property int|null $received_by
 * @property Carbon|null $received_at
 * @property bool $received_on_behalf
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property string|null $close_note
 */
class Movement extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => MovementStatus::class,
            'planned_on' => 'date:Y-m-d',
            'expected_arrival_on' => 'date:Y-m-d',
            'decided_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
            'closed_at' => 'datetime',
            'received_on_behalf' => 'boolean',
        ];
    }

    /** @return HasMany<MovementItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(MovementItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<Department, $this> */
    public function toDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'to_department_id');
    }

    /** @return BelongsTo<CostCentre, $this> */
    public function toCostCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class, 'to_cost_centre_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    /** @return BelongsTo<Custodian, $this> */
    public function toCustodian(): BelongsTo
    {
        return $this->belongsTo(Custodian::class, 'to_custodian_id');
    }

    /** In transit and past the day it was expected to arrive. */
    public function isOverdue(?Carbon $today = null): bool
    {
        return $this->status === MovementStatus::InTransit
            && $this->expected_arrival_on !== null
            && $this->expected_arrival_on->lt(($today ?? Carbon::today())->startOfDay());
    }
}
