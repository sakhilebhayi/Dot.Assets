<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\AssetCondition;
use App\Enums\Permission;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

/** One row per condition assessment. */
class ConditionReport extends ReportDefinition
{
    public function key(): string
    {
        return 'condition';
    }

    public function label(): string
    {
        return 'Condition assessments';
    }

    public function description(): string
    {
        return 'Each assessment of an asset: the condition found, the one before it, whether it was a drop, and who assessed it.';
    }

    public function section(): string
    {
        return 'Movement and condition';
    }

    public function viewPermission(): Permission
    {
        return Permission::ConditionsView;
    }

    public function from(): string
    {
        return 'condition_assessments as ca';
    }

    public function alias(): string
    {
        return 'ca';
    }

    public function idExpr(): string
    {
        return 'ca.id';
    }

    public function assetExpr(): ?string
    {
        return 'ca.asset_id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'assets', 'a', 'a.id = ca.asset_id', 'inner');
        $this->join($query, 'departments', 'd', 'd.id = a.department_id');
        $this->joinUser($query, 'u', 'u.id = ca.assessed_by');
    }

    protected function defineColumns(): array
    {
        $conditions = $this->enumOptions(AssetCondition::class);

        return [
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('asset', 'Asset', 'a.description'),
            new ReportColumn('department', 'Department', 'd.name', groupable: true),
            new ReportColumn('condition', 'Condition found', 'ca.condition', 'enum', groupable: true, options: $conditions),
            new ReportColumn('previous_condition', 'Condition before', 'ca.previous_condition', 'enum', groupable: true, options: $conditions),
            new ReportColumn('deteriorated', 'Dropped', 'case when ca.deteriorated then 1 else 0 end', 'bool', groupable: true),
            new ReportColumn('assessed_on', 'Assessed', 'ca.assessed_on', 'date'),
            new ReportColumn('assessed_by', 'Assessed by', 'u.name', groupable: true),
            new ReportColumn('notes', 'Notes', 'ca.notes'),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['a.asset_number', 'a.description']),
            new ReportFilter('condition', 'Condition found', 'enum', ['ca.condition'], $this->enumOptions(AssetCondition::class)),
            new ReportFilter('assessed_from', 'Assessed from', 'from', ['ca.assessed_on']),
            new ReportFilter('assessed_to', 'Assessed to', 'to', ['ca.assessed_on']),
            new ReportFilter('dropped', 'Only those that dropped', 'flag', [], [], 'ca.deteriorated'),
        ];
    }

    public function defaultColumns(): array
    {
        return ['asset_number', 'asset', 'condition', 'previous_condition', 'deteriorated', 'assessed_on', 'assessed_by'];
    }

    public function defaultSort(): array
    {
        return ['assessed_on', 'desc'];
    }
}
