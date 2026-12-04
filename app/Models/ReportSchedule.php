<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * When a person wants a saved report delivered. Data only: nothing sends it until the notification engine (P9) exists, and the page says so.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $saved_report_id
 * @property int $created_by
 * @property string $frequency
 * @property string $format
 * @property bool $active
 * @property Carbon|null $last_run_at
 */
class ReportSchedule extends Model
{
    use BelongsToOrganisation;

    public const FREQUENCIES = ['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month'];

    public const FORMATS = ['csv' => 'CSV', 'xlsx' => 'Excel'];

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['active' => 'boolean', 'last_run_at' => 'datetime'];
    }

    /** @return BelongsTo<SavedReport, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(SavedReport::class, 'saved_report_id');
    }
}
