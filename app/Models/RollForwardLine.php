<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * One ledger line of a run, checked: opening + additions - disposals - depreciation against the closing balance, and (for the general ledger) the closing
 * balance against what the financial register and the asset register hold for the account.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $run_id
 * @property string $source
 * @property string $gl_account
 * @property string $asset_class
 * @property int $opening_cents
 * @property int $additions_cents
 * @property int $disposals_cents
 * @property int $depreciation_cents
 * @property int $closing_cents
 * @property int $expected_closing_cents
 * @property int $variance_cents
 * @property int|null $continuity_cents
 * @property int|null $finance_register_cents
 * @property int|null $register_cents
 */
class RollForwardLine extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    protected $table = 'reconciliation_rollforward';

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];
}
