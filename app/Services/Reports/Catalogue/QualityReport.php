<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\AssetLifecycle;
use App\Enums\Permission;
use App\Models\Department;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

/** The register's gaps, one row per asset, each gap a yes or no: what the data-quality page counts, as a list someone can work through. */
class QualityReport extends ReportDefinition
{
    private const GAPS = [
        'no_location' => ['No location', 'a.location_id is null'],
        'no_cost_centre' => ['No cost centre', 'a.cost_centre_id is null'],
        'no_custodian' => ['No custodian', 'a.custodian_id is null'],
        'no_barcode' => ['No barcode', 'a.barcode is null'],
        'no_serial' => ['No serial number', 'a.serial_number is null'],
        'no_cost' => ['No cost recorded', 'a.acquisition_cost_cents = 0'],
        'never_verified' => ['Never verified', 'a.last_verified_at is null'],
    ];

    public function key(): string
    {
        return 'quality';
    }

    public function label(): string
    {
        return 'Register gaps';
    }

    public function description(): string
    {
        return 'Assets with something missing: a place, a cost centre, a custodian, a barcode, a serial number, a cost, or a verification. Each gap is a Yes or No, so you can count them or filter to the ones to fix.';
    }

    public function section(): string
    {
        return 'Register';
    }

    public function viewPermission(): Permission
    {
        return Permission::QualityView;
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
    }

    public function baseCondition(Builder $query, array $filters): void
    {
        $query->whereNull('a.archived_at')->where('a.lifecycle', '!=', AssetLifecycle::Disposed->value);
    }

    protected function defineColumns(): array
    {
        $columns = [
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('description', 'Description', 'a.description'),
            new ReportColumn('department', 'Department', 'd.name', groupable: true),
        ];

        foreach (self::GAPS as $key => [$label, $predicate]) {
            $columns[] = new ReportColumn($key, $label, "case when {$predicate} then 1 else 0 end", 'bool', groupable: true);
        }

        return $columns;
    }

    protected function defineFilters(): array
    {
        $filters = [
            new ReportFilter('q', 'Search', 'text', ['a.asset_number', 'a.description']),
            new ReportFilter('department', 'Department', 'enum', ['a.department_id'], Department::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all()),
        ];

        foreach (self::GAPS as $key => [$label, $predicate]) {
            $filters[] = new ReportFilter('only_'.$key, 'Only: '.strtolower($label), 'flag', [], [], $predicate);
        }

        return $filters;
    }

    public function defaultColumns(): array
    {
        return ['asset_number', 'description', 'department', 'no_location', 'no_custodian', 'no_barcode', 'never_verified'];
    }

    public function defaultSort(): array
    {
        return ['asset_number', 'asc'];
    }
}
