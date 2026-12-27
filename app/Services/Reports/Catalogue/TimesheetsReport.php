<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\Permission;
use App\Enums\TimesheetActivity;
use App\Enums\TimesheetStatus;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

/** One row per timesheet entry. */
class TimesheetsReport extends ReportDefinition
{
    public function key(): string
    {
        return 'timesheets';
    }

    public function label(): string
    {
        return 'Timesheet entries';
    }

    public function description(): string
    {
        return 'The time people recorded, by day, activity and contract, with the state of the week it belongs to. The hours add up.';
    }

    public function section(): string
    {
        return 'Support and service';
    }

    public function viewPermission(): Permission
    {
        return Permission::TimesheetsView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::TimesheetsExport;
    }

    public function from(): string
    {
        return 'timesheet_entries as te';
    }

    public function alias(): string
    {
        return 'te';
    }

    public function idExpr(): string
    {
        return 'te.id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'timesheets', 'ts', 'ts.id = te.timesheet_id', 'inner');
        $this->join($query, 'sla_contracts', 'sc', 'sc.id = te.sla_contract_id');
        $this->joinUser($query, 'u', 'u.id = ts.user_id');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('person', 'Person', 'u.name', groupable: true),
            new ReportColumn('work_date', 'Day', 'te.work_date', 'date'),
            new ReportColumn('week_start', 'Week starting', 'ts.week_start', 'date', groupable: true),
            new ReportColumn('activity', 'Activity', 'te.activity', 'enum', groupable: true, options: $this->enumOptions(TimesheetActivity::class)),
            new ReportColumn('contract', 'Contract', 'sc.reference', groupable: true),
            new ReportColumn('status', 'Week state', 'ts.status', 'enum', groupable: true, options: $this->enumOptions(TimesheetStatus::class)),
            new ReportColumn('minutes', 'Minutes', 'te.minutes', 'number', sums: true),
            new ReportColumn('hours', 'Hours', 'round(te.minutes / 60.0, 2)', 'number', sums: true),
            new ReportColumn('notes', 'Notes', 'te.notes'),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['u.name', 'te.notes', 'sc.reference']),
            new ReportFilter('activity', 'Activity', 'enum', ['te.activity'], $this->enumOptions(TimesheetActivity::class)),
            new ReportFilter('status', 'Week state', 'enum', ['ts.status'], $this->enumOptions(TimesheetStatus::class)),
            new ReportFilter('day_from', 'Day from', 'from', ['te.work_date']),
            new ReportFilter('day_to', 'Day to', 'to', ['te.work_date']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['person', 'work_date', 'activity', 'contract', 'status', 'hours'];
    }

    public function defaultSort(): array
    {
        return ['work_date', 'desc'];
    }
}
