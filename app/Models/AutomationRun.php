<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What one run of a rule found and did. A real run claims its period (the unique claim), so a rule speaks at most once per day, week, month or quarter; a dry run
 * has no claim, changes nothing and tells nobody.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $rule_id
 * @property string $check_key
 * @property string $period_key
 * @property string|null $claim
 * @property bool $dry_run
 * @property string $status
 * @property int $found
 * @property int $told
 * @property string|null $summary
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
class AutomationRun extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['dry_run' => 'boolean', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
