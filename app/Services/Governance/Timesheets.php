<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\TimesheetActivity;
use App\Enums\TimesheetStatus;
use App\Models\SlaContract;
use App\Models\SupportCall;
use App\Models\Timesheet;
use App\Models\TimesheetEntry;
use App\Models\User;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Timesheets (spec section 38): one sheet per person per week (Monday to Sunday), made of entries against a day, an activity and optionally a contract or a
 * support call. The person submits it, someone else approves it or sends it back, and once approved it is locked: the service and the entry model both refuse
 * any change. Only approved time counts towards utilisation.
 */
class Timesheets
{
    public const MAX_DAY_MINUTES = 1440;

    public function __construct(private readonly ApprovalGuard $guard, private readonly AuditLog $audit) {}

    /** The Monday of the week a date is in. */
    public static function weekStart(CarbonImmutable $date): CarbonImmutable
    {
        return $date->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
    }

    /** The person's sheet for a week; made (as a draft) the first time they open it. */
    public function forWeek(User $user, CarbonImmutable $week): Timesheet
    {
        $monday = self::weekStart($week)->toDateString();

        return Timesheet::query()->firstOrCreate(['user_id' => $user->getKey(), 'week_start' => $monday], ['status' => TimesheetStatus::Draft, 'total_minutes' => 0]);
    }

    /** @throws GovernanceRefused */
    public function addEntry(Timesheet $sheet, User $actor, string $date, int $minutes, TimesheetActivity $activity, ?int $contractId, ?string $callReference, ?string $notes): TimesheetEntry
    {
        return DB::transaction(function () use ($sheet, $actor, $date, $minutes, $activity, $contractId, $callReference, $notes): TimesheetEntry {
            $locked = $this->editable($sheet, $actor);

            try {
                $day = CarbonImmutable::parse($date)->startOfDay();
            } catch (\Throwable) {
                throw new GovernanceRefused('Give the day the time was spent.');
            }

            $monday = CarbonImmutable::parse($locked->week_start->toDateString());

            if ($day->lessThan($monday) || $day->greaterThan($monday->addDays(6))) {
                throw new GovernanceRefused('That day is not in the week of this timesheet.');
            }

            if ($minutes < 1 || $minutes > self::MAX_DAY_MINUTES) {
                throw new GovernanceRefused('Enter between 1 minute and 24 hours.');
            }

            $already = (int) TimesheetEntry::query()->where('timesheet_id', $locked->getKey())->where('work_date', $day->toDateString())->sum('minutes');

            if ($already + $minutes > self::MAX_DAY_MINUTES) {
                throw new GovernanceRefused('That would be more than 24 hours on one day.');
            }

            // Contracts are company-wide records: a person whose role does not cover the whole company cannot name one.
            if ($contractId !== null && ! Gate::forUser($actor)->allows('viewAny', SlaContract::class)) {
                throw new GovernanceRefused('That contract was not found.');
            }

            $call = null;

            if ($callReference !== null && trim($callReference) !== '') {
                $call = SupportCall::query()->where('reference', strtoupper(trim($callReference)))->first();

                // A call the person may not see is "not found": no call-reference oracle across departments (round 3 review F4).
                if ($call === null || ! Gate::forUser($actor)->allows('view', $call)) {
                    throw new GovernanceRefused("The call {$callReference} was not found.");
                }
            }

            $entry = TimesheetEntry::query()->create([
                'timesheet_id' => $locked->getKey(), 'work_date' => $day->toDateString(), 'minutes' => $minutes, 'activity' => $activity, 'sla_contract_id' => $contractId,
                'support_call_id' => $call?->getKey(), 'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null,
            ]);
            $this->retotal($locked);

            return $entry;
        });
    }

    /** @throws GovernanceRefused */
    public function removeEntry(Timesheet $sheet, User $actor, TimesheetEntry $entry): void
    {
        DB::transaction(function () use ($sheet, $actor, $entry): void {
            $locked = $this->editable($sheet, $actor);

            if ($entry->timesheet_id !== $locked->getKey()) {
                throw new GovernanceRefused('That entry is not on this timesheet.');
            }

            $entry->delete();
            $this->retotal($locked);
        });
    }

    /** @throws GovernanceRefused */
    public function submit(Timesheet $sheet, User $actor): Timesheet
    {
        return DB::transaction(function () use ($sheet, $actor): Timesheet {
            $locked = $this->editable($sheet, $actor);

            if (! TimesheetEntry::query()->where('timesheet_id', $locked->getKey())->exists()) {
                throw new GovernanceRefused('A timesheet with no time on it cannot be submitted.');
            }

            $this->retotal($locked);
            $locked->forceFill(['status' => TimesheetStatus::Submitted, 'submitted_at' => CarbonImmutable::now(), 'decided_by' => null, 'decided_at' => null, 'decision_note' => null])->save();
            $this->audit->record('timesheet.submitted', ['subject' => $locked, 'actor' => $actor, 'after' => ['week' => $locked->week_start->toDateString(), 'minutes' => $locked->total_minutes]]);

            return $locked->refresh();
        });
    }

    /**
     * Approve or send back. Never the person whose time it is.
     *
     * @throws GovernanceRefused
     */
    public function decide(Timesheet $sheet, User $approver, bool $approve, ?string $note): Timesheet
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if (! $approve && $note === null) {
            throw new GovernanceRefused('Say what needs correcting.');
        }

        return DB::transaction(function () use ($sheet, $approver, $approve, $note): Timesheet {
            $locked = Timesheet::query()->lockForUpdate()->findOrFail($sheet->getKey());

            if ($locked->status !== TimesheetStatus::Submitted) {
                throw new GovernanceRefused('This timesheet is not waiting for a decision.');
            }

            try {
                $this->guard->assertDifferentPeople($locked->user_id, $approver->getKey(), 'timesheet');
            } catch (ApprovalRefused $e) {
                throw new GovernanceRefused($e->getMessage());
            }

            $locked->forceFill(['status' => $approve ? TimesheetStatus::Approved : TimesheetStatus::Rejected, 'decided_by' => $approver->getKey(), 'decided_at' => CarbonImmutable::now(), 'decision_note' => $note])->save();
            $this->audit->record($approve ? 'timesheet.approved' : 'timesheet.rejected', ['subject' => $locked, 'actor' => $approver, 'reason' => $note, 'after' => ['week' => $locked->week_start->toDateString(), 'minutes' => $locked->total_minutes], 'approval_status' => $approve ? 'approved' : 'rejected']);

            return $locked->refresh();
        });
    }

    /** @throws GovernanceRefused */
    private function editable(Timesheet $sheet, User $actor): Timesheet
    {
        $locked = Timesheet::query()->lockForUpdate()->findOrFail($sheet->getKey());

        if ($locked->user_id !== $actor->getKey()) {
            throw new GovernanceRefused('A timesheet is kept by the person whose time it is.');
        }

        if (! $locked->status->isEditable()) {
            throw new GovernanceRefused($locked->status === TimesheetStatus::Approved ? 'An approved timesheet is locked.' : 'This timesheet is waiting for a decision and cannot change.');
        }

        return $locked;
    }

    private function retotal(Timesheet $sheet): void
    {
        $sheet->forceFill(['total_minutes' => (int) TimesheetEntry::query()->where('timesheet_id', $sheet->getKey())->sum('minutes')])->save();
    }
}
