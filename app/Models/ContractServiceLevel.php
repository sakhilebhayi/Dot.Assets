<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ContractMetric;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a contract promises for one measure, and the credit owed (a share of the monthly fee) for each point missed, up to a cap. Figures are basis points: 9500 is 95%.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $sla_contract_id
 * @property ContractMetric $metric
 * @property int $target_basis_points
 * @property int $credit_basis_points
 * @property int $credit_cap_basis_points
 */
class ContractServiceLevel extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['metric' => ContractMetric::class];
    }

    /** @return BelongsTo<SlaContract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(SlaContract::class, 'sla_contract_id');
    }
}
