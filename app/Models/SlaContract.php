<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ContractStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A service contract with a supplier: its dates, its fee, the service levels it promises and the credits owed when one is missed.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property string $vendor
 * @property string $title
 * @property string|null $description
 * @property ContractStatus $status
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property int $renewal_notice_days
 * @property int $monthly_fee_cents
 * @property int|null $sla_policy_id
 * @property int $manager_id
 */
class SlaContract extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['status' => ContractStatus::class, 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** @return BelongsTo<SlaPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    /** @return HasMany<ContractServiceLevel, $this> */
    public function levels(): HasMany
    {
        return $this->hasMany(ContractServiceLevel::class, 'sla_contract_id');
    }
}
