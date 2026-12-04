<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * An organisation's governance settings: the weekly capacity a timesheet is measured against, the pass rate a release needs and the worst open defect that blocks it.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $weekly_capacity_minutes
 * @property int $uat_pass_percent
 * @property int $defect_block_severity
 */
class GovernanceSetting extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];
}
