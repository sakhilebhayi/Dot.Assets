<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\TimesheetStatus;
use App\Models\Timesheet;
use App\Models\TimesheetEntry;
use Carbon\CarbonImmutable;

/**
 * Utilisation (spec section 38): approved minutes against the capacity of the weeks in the period (weekly capacity times the number of Mondays in it, per
 * person). Time on a sheet still waiting for approval is shown beside it and never counted.
 */
class Utilisation
{
    public function __construct(private readonly GovernanceDefaults $defaults) {}

    /**
     * @return array{weeks: int, capacity: int, people: list<array{user_id: int, name: string, approved: int, pending: int, capacity: int, percent: int|null}>, by_activity: array<string, int>, by_contract: array<int, int>, approved: int, pending: int}
     */
    public function forPeriod(CarbonImmutable $from, CarbonImmutable $to, ?int $userId = null): array
    {
        $firstMonday = Timesheets::weekStart($from);
        $lastMonday = Timesheets::weekStart($to);
        $weeks = (int) ($firstMonday->diffInWeeks($lastMonday)) + 1;
        $capacity = $this->defaults->settings()->weekly_capacity_minutes;

        $sheets = Timesheet::query()->whereBetween('week_start', [$firstMonday->toDateString(), $lastMonday->toDateString()])->whereIn('status', [TimesheetStatus::Approved->value, TimesheetStatus::Submitted->value])
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))->with('owner:id,name')->get();

        $people = [];

        foreach ($sheets as $sheet) {
            $row = $people[$sheet->user_id] ?? ['user_id' => $sheet->user_id, 'name' => (string) $sheet->owner?->name, 'approved' => 0, 'pending' => 0, 'capacity' => $weeks * $capacity, 'percent' => null];
            $row[$sheet->status === TimesheetStatus::Approved ? 'approved' : 'pending'] += $sheet->total_minutes;
            $people[$sheet->user_id] = $row;
        }

        foreach ($people as &$row) {
            $row['percent'] = $row['capacity'] > 0 ? (int) round(100 * $row['approved'] / $row['capacity']) : null;
        }

        unset($row);
        usort($people, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        $entries = TimesheetEntry::query()->whereIn('timesheet_id', $sheets->where('status', TimesheetStatus::Approved)->pluck('id'))->get(['activity', 'sla_contract_id', 'minutes']);
        $byActivity = [];
        $byContract = [];

        foreach ($entries as $entry) {
            $byActivity[$entry->activity->value] = ($byActivity[$entry->activity->value] ?? 0) + $entry->minutes;

            if ($entry->sla_contract_id !== null) {
                $byContract[$entry->sla_contract_id] = ($byContract[$entry->sla_contract_id] ?? 0) + $entry->minutes;
            }
        }

        return [
            'weeks' => $weeks, 'capacity' => $capacity, 'people' => $people, 'by_activity' => $byActivity, 'by_contract' => $byContract,
            'approved' => (int) array_sum(array_column($people, 'approved')), 'pending' => (int) array_sum(array_column($people, 'pending')),
        ];
    }
}
