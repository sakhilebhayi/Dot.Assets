<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Enums\Permission;
use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Department;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class AssetsReport extends ReportDefinition
{
    public function key(): string
    {
        return 'assets';
    }

    public function label(): string
    {
        return 'Asset register';
    }

    public function description(): string
    {
        return 'Every asset with where it is, who has it, what it cost and what it is worth. Archived assets are left out unless you tick the box.';
    }

    public function section(): string
    {
        return 'Register';
    }

    public function viewPermission(): Permission
    {
        return Permission::AssetsView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::AssetsExport;
    }

    public function from(): string
    {
        return 'assets as a';
    }

    public function alias(): string
    {
        return 'a';
    }

    public function idExpr(): string
    {
        return 'a.id';
    }

    public function assetExpr(): ?string
    {
        return 'a.id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'departments', 'd', 'd.id = a.department_id');
        $this->join($query, 'cost_centres', 'cc', 'cc.id = a.cost_centre_id');
        $this->join($query, 'locations', 'l', 'l.id = a.location_id');
        $this->join($query, 'asset_categories', 'c', 'c.id = a.category_id');
        $this->join($query, 'custodians', 'cu', 'cu.id = a.custodian_id');
    }

    public function baseCondition(Builder $query, array $filters): void
    {
        if (! isset($filters['archived'])) {
            $query->whereNull('a.archived_at');
        }
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('description', 'Description', 'a.description'),
            new ReportColumn('category', 'Category', 'c.name', groupable: true),
            new ReportColumn('department', 'Department', 'd.name', groupable: true),
            new ReportColumn('cost_centre', 'Cost centre', 'cc.code', groupable: true),
            new ReportColumn('location', 'Location', 'l.name', groupable: true),
            new ReportColumn('custodian', 'Custodian', 'cu.name'),
            new ReportColumn('status', 'Status', 'a.status', 'enum', groupable: true, options: $this->enumOptions(AssetStatus::class)),
            new ReportColumn('lifecycle', 'Lifecycle', 'a.lifecycle', 'enum', groupable: true, options: $this->enumOptions(AssetLifecycle::class)),
            new ReportColumn('condition', 'Condition', 'a.condition', 'enum', groupable: true, options: $this->enumOptions(AssetCondition::class)),
            new ReportColumn('ownership', 'Ownership', 'a.ownership', 'enum', groupable: true, options: $this->enumOptions(AssetOwnership::class)),
            new ReportColumn('acquisition_date', 'Acquired', 'a.acquisition_date', 'date'),
            new ReportColumn('acquisition_cost', 'Cost', 'a.acquisition_cost_cents', 'money', sums: true),
            new ReportColumn('current_value', 'Current value', 'a.current_value_cents', 'money', sums: true),
            new ReportColumn('serial_number', 'Serial number', 'a.serial_number'),
            new ReportColumn('barcode', 'Barcode', 'a.barcode'),
            new ReportColumn('gl_account', 'GL account', 'a.gl_account', groupable: true),
            new ReportColumn('financial_reference', 'Financial reference', 'a.financial_reference'),
            new ReportColumn('last_verified_at', 'Last verified', 'a.last_verified_at', 'datetime'),
            new ReportColumn('last_assessed_on', 'Last assessed', 'a.last_assessed_on', 'date'),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['a.asset_number', 'a.description', 'a.serial_number', 'a.barcode']),
            new ReportFilter('status', 'Status', 'enum', ['a.status'], $this->enumOptions(AssetStatus::class)),
            new ReportFilter('lifecycle', 'Lifecycle', 'enum', ['a.lifecycle'], $this->enumOptions(AssetLifecycle::class)),
            new ReportFilter('condition', 'Condition', 'enum', ['a.condition'], $this->enumOptions(AssetCondition::class)),
            new ReportFilter('department', 'Department', 'enum', ['a.department_id'], Department::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all()),
            new ReportFilter('cost_centre', 'Cost centre', 'enum', ['a.cost_centre_id'], CostCentre::query()->orderBy('code')->get()->mapWithKeys(fn ($c) => [(string) $c->id => $c->code.' '.$c->name])->all()),
            new ReportFilter('category', 'Category', 'enum', ['a.category_id'], AssetCategory::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all()),
            new ReportFilter('acquired_from', 'Acquired from', 'from', ['a.acquisition_date']),
            new ReportFilter('acquired_to', 'Acquired to', 'to', ['a.acquisition_date']),
            new ReportFilter('archived', 'Include archived assets', 'flag'),
        ];
    }

    public function defaultColumns(): array
    {
        return ['asset_number', 'description', 'category', 'department', 'location', 'status', 'condition', 'current_value'];
    }

    public function defaultSort(): array
    {
        return ['asset_number', 'asc'];
    }
}
