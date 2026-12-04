<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One piece of maintenance work on one asset, from a plan or raised by hand, optionally linked to the support call that asked for it.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property int|null $maintenance_plan_id
 * @property int $asset_id
 * @property int|null $support_call_id
 * @property string $title
 * @property string $status
 * @property Carbon $due_on
 * @property Carbon|null $completed_on
 * @property int|null $cost_cents
 * @property string|null $notes
 * @property int|null $assigned_to
 */
class WorkOrder extends Model
{
    use BelongsToOrganisation;

    public const OPEN = 'open';

    public const IN_PROGRESS = 'in_progress';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::OPEN => 'Open', self::IN_PROGRESS => 'In progress', self::DONE => 'Done', self::CANCELLED => 'Cancelled'];

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'completed_on' => 'date:Y-m-d', 'started_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::OPEN, self::IN_PROGRESS], true);
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return BelongsTo<MaintenancePlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'maintenance_plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
