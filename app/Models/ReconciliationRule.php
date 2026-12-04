<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * The matching rules and tolerances of one organisation (the defaults are in ReconciliationRules).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $cost_tolerance_cents
 * @property int $cost_tolerance_bp
 * @property int $value_tolerance_cents
 * @property int $value_tolerance_bp
 * @property int $date_tolerance_days
 * @property int $rollforward_tolerance_cents
 * @property bool $match_asset_number
 * @property bool $match_financial_reference
 * @property bool $match_barcode
 * @property bool $match_rfid
 * @property bool $match_serial
 * @property bool $match_fuzzy
 * @property int $possible_threshold
 * @property int $high_threshold
 * @property int $auto_link_threshold
 * @property int $due_days
 * @property int|null $updated_by
 */
class ReconciliationRule extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'match_asset_number' => 'boolean', 'match_financial_reference' => 'boolean', 'match_barcode' => 'boolean', 'match_rfid' => 'boolean',
            'match_serial' => 'boolean', 'match_fuzzy' => 'boolean',
        ];
    }
}
