<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A fixed-asset line of an imported general ledger or annual financial statement: opening, additions, disposals, depreciation and closing for one account and
 * asset class in one period. Read by reconciliation (roll-forward, additions and the ledger-to-register checks).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $batch_id
 * @property string $source
 * @property Carbon $period_end
 * @property Carbon|null $period_start
 * @property string $gl_account
 * @property string $asset_class
 * @property int $opening_cents
 * @property int $additions_cents
 * @property int $disposals_cents
 * @property int $depreciation_cents
 * @property int $closing_cents
 */
class LedgerLine extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['period_end' => 'date', 'period_start' => 'date'];
    }
}
