<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\ChangeOutcome;
use App\Enums\ChangeStatus;
use App\Enums\ChangeType;
use App\Enums\Permission;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class ChangesReport extends ReportDefinition
{
    public function key(): string
    {
        return 'changes';
    }

    public function label(): string
    {
        return 'Changes';
    }

    public function description(): string
    {
        return 'Every change request with its type, risk, window, who asked, and how it turned out.';
    }

    public function section(): string
    {
        return 'Change and release';
    }

    public function viewPermission(): Permission
    {
        return Permission::ChangesView;
    }

    public function from(): string
    {
        return 'change_requests as cr';
    }

    public function alias(): string
    {
        return 'cr';
    }

    public function idExpr(): string
    {
        return 'cr.id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'releases', 'rl', 'rl.id = cr.release_id');
        $this->joinUser($query, 'u', 'u.id = cr.requester_id');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('reference', 'Change', 'cr.reference'),
            new ReportColumn('title', 'Title', 'cr.title'),
            new ReportColumn('type', 'Type', 'cr.type', 'enum', groupable: true, options: $this->enumOptions(ChangeType::class)),
            new ReportColumn('status', 'State', 'cr.status', 'enum', groupable: true, options: $this->enumOptions(ChangeStatus::class)),
            new ReportColumn('risk', 'Risk (1 to 4)', 'cr.risk', 'number', groupable: true),
            new ReportColumn('impact', 'Impact (1 to 4)', 'cr.impact', 'number', groupable: true),
            new ReportColumn('requester', 'Requested by', 'u.name', groupable: true),
            new ReportColumn('window_start', 'Window starts', 'cr.window_start', 'datetime'),
            new ReportColumn('window_end', 'Window ends', 'cr.window_end', 'datetime'),
            new ReportColumn('implemented_at', 'Implemented', 'cr.implemented_at', 'datetime'),
            new ReportColumn('outcome', 'Outcome', 'cr.outcome', 'enum', groupable: true, options: $this->enumOptions(ChangeOutcome::class)),
            new ReportColumn('release', 'Release', 'rl.reference', groupable: true),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['cr.reference', 'cr.title']),
            new ReportFilter('type', 'Type', 'enum', ['cr.type'], $this->enumOptions(ChangeType::class)),
            new ReportFilter('status', 'State', 'enum', ['cr.status'], $this->enumOptions(ChangeStatus::class)),
            new ReportFilter('outcome', 'Outcome', 'enum', ['cr.outcome'], $this->enumOptions(ChangeOutcome::class)),
            new ReportFilter('window_from', 'Window from', 'from', ['cr.window_start']),
            new ReportFilter('window_to', 'Window to', 'to', ['cr.window_start']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['reference', 'title', 'type', 'status', 'risk', 'requester', 'window_start', 'outcome'];
    }

    public function defaultSort(): array
    {
        return ['reference', 'desc'];
    }
}
