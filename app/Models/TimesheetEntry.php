<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TimesheetActivity;
use App\Enums\TimesheetStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Minutes spent on one day, on one kind of work, optionally against a contract or a support call.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $timesheet_id
 * @property Carbon $work_date
 * @property int $minutes
 * @property TimesheetActivity $activity
 * @property int|null $sla_contract_id
 * @property int|null $support_call_id
 * @property string|null $notes
 */
class TimesheetEntry extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** An approved timesheet is locked: no entry on it can be added, changed or removed, whoever asks. */
    protected static function booted(): void
    {
        $guard = function (self $entry): void {
            $sheet = Timesheet::query()->find($entry->timesheet_id);

            if ($sheet !== null && $sheet->status === TimesheetStatus::Approved) {
                throw new \LogicException('An approved timesheet is locked.');
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['activity' => TimesheetActivity::class, 'work_date' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<Timesheet, $this> */
    public function timesheet(): BelongsTo
    {
        return $this->belongsTo(Timesheet::class, 'timesheet_id');
    }

    /** @return BelongsTo<SlaContract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(SlaContract::class, 'sla_contract_id');
    }

    /** @return BelongsTo<SupportCall, $this> */
    public function call(): BelongsTo
    {
        return $this->belongsTo(SupportCall::class, 'support_call_id');
    }
}
