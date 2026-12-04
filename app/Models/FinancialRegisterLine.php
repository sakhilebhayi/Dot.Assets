<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A line of an imported financial register (the fixed-asset register of the finance system) as at a date. Read by reconciliation (P4) and the data-quality score.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $batch_id
 * @property Carbon $as_at
 * @property string $asset_number
 * @property string|null $description
 * @property Carbon|null $acquisition_date
 * @property int $cost_cents
 * @property int $accumulated_depreciation_cents
 * @property int $carrying_value_cents
 * @property string|null $gl_account
 * @property string|null $cost_centre_code
 * @property bool $disposed
 */
class FinancialRegisterLine extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['as_at' => 'date', 'acquisition_date' => 'date', 'disposed' => 'boolean'];
    }
}
