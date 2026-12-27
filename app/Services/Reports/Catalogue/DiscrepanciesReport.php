<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\Permission;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class DiscrepanciesReport extends ReportDefinition
{
    public function key(): string
    {
        return 'discrepancies';
    }

    public function label(): string
    {
        return 'Verification discrepancies';
    }

    public function description(): string
    {
        return 'The differences verification found between the register and what was seen, and what was decided about each.';
    }

    public function section(): string
    {
        return 'Verification';
    }

    public function viewPermission(): Permission
    {
        return Permission::VerificationReport;
    }

    public function from(): string
    {
        return 'verification_discrepancies as vd';
    }

    public function alias(): string
    {
        return 'vd';
    }

    public function idExpr(): string
    {
        return 'vd.id';
    }

    public function assetExpr(): ?string
    {
        return 'vd.asset_id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'verification_projects', 'vp', 'vp.id = vd.project_id', 'inner');
        $this->join($query, 'assets', 'a', 'a.id = vd.asset_id');
        $this->joinUser($query, 'u', 'u.id = vd.decided_by');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('project', 'Project', 'vp.name', groupable: true),
            new ReportColumn('type', 'Kind', 'vd.type', 'enum', groupable: true, options: $this->enumOptions(DiscrepancyType::class)),
            new ReportColumn('status', 'State', 'vd.status', 'enum', groupable: true, options: $this->enumOptions(DiscrepancyStatus::class)),
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('asset', 'Asset', 'a.description'),
            new ReportColumn('raised_at', 'Raised', 'vd.created_at', 'datetime'),
            new ReportColumn('decided_by', 'Decided by', 'u.name', groupable: true),
            new ReportColumn('decided_at', 'Decided', 'vd.decided_at', 'datetime'),
            new ReportColumn('decision_note', 'Decision note', 'vd.decision_note'),
            new ReportColumn('register_changed', 'Changed the register', 'case when vd.register_changed then 1 else 0 end', 'bool', groupable: true),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['a.asset_number', 'a.description']),
            new ReportFilter('type', 'Kind', 'enum', ['vd.type'], $this->enumOptions(DiscrepancyType::class)),
            new ReportFilter('status', 'State', 'enum', ['vd.status'], $this->enumOptions(DiscrepancyStatus::class)),
            new ReportFilter('raised_from', 'Raised from', 'from', ['vd.created_at']),
            new ReportFilter('raised_to', 'Raised to', 'to', ['vd.created_at']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['project', 'type', 'status', 'asset_number', 'asset', 'raised_at', 'decided_by'];
    }

    public function defaultSort(): array
    {
        return ['raised_at', 'desc'];
    }
}
