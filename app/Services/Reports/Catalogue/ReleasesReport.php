<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\Permission;
use App\Enums\ReleaseStatus;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class ReleasesReport extends ReportDefinition
{
    public function key(): string
    {
        return 'releases';
    }

    public function label(): string
    {
        return 'Releases';
    }

    public function description(): string
    {
        return 'Each release with its state, planned and deployed dates and how many changes and open defects it carries.';
    }

    public function section(): string
    {
        return 'Change and release';
    }

    public function viewPermission(): Permission
    {
        return Permission::ReleasesView;
    }

    public function from(): string
    {
        return 'releases as rl';
    }

    public function alias(): string
    {
        return 'rl';
    }

    public function idExpr(): string
    {
        return 'rl.id';
    }

    public function joins(Builder $query): void
    {
        $this->joinUser($query, 'u', 'u.id = rl.manager_id');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('reference', 'Release', 'rl.reference'),
            new ReportColumn('name', 'Name', 'rl.name'),
            new ReportColumn('version', 'Version', 'rl.version'),
            new ReportColumn('status', 'State', 'rl.status', 'enum', groupable: true, options: $this->enumOptions(ReleaseStatus::class)),
            new ReportColumn('manager', 'Manager', 'u.name', groupable: true),
            new ReportColumn('planned_on', 'Planned', 'rl.planned_on', 'date'),
            new ReportColumn('deployed_at', 'Deployed', 'rl.deployed_at', 'datetime'),
            new ReportColumn('changes', 'Changes', '(select count(*) from change_requests cx where cx.release_id = rl.id)', 'number', sums: true),
            new ReportColumn('open_defects', 'Open defects', "(select count(*) from defects df where df.release_id = rl.id and df.status in ('open','fixed'))", 'number', sums: true),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['rl.reference', 'rl.name']),
            new ReportFilter('status', 'State', 'enum', ['rl.status'], $this->enumOptions(ReleaseStatus::class)),
            new ReportFilter('planned_from', 'Planned from', 'from', ['rl.planned_on']),
            new ReportFilter('planned_to', 'Planned to', 'to', ['rl.planned_on']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['reference', 'name', 'version', 'status', 'manager', 'planned_on', 'deployed_at', 'changes'];
    }

    public function defaultSort(): array
    {
        return ['planned_on', 'desc'];
    }
}
