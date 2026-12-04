<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\MovementItemStatus;
use App\Enums\MovementStatus;
use App\Enums\Permission;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

/** One row per asset in a movement. */
class MovementsReport extends ReportDefinition
{
    public function key(): string
    {
        return 'movements';
    }

    public function label(): string
    {
        return 'Movements';
    }

    public function description(): string
    {
        return 'Every asset in every movement: where it came from, where it was going, and whether it arrived.';
    }

    public function section(): string
    {
        return 'Movement and condition';
    }

    public function viewPermission(): Permission
    {
        return Permission::MovementsView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::MovementsExport;
    }

    public function from(): string
    {
        return 'movement_items as mi';
    }

    public function alias(): string
    {
        return 'mi';
    }

    public function idExpr(): string
    {
        return 'mi.id';
    }

    public function assetExpr(): ?string
    {
        return 'mi.asset_id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'movements', 'm', 'm.id = mi.movement_id', 'inner');
        $this->join($query, 'assets', 'a', 'a.id = mi.asset_id');
        $this->join($query, 'departments', 'fd', 'fd.id = mi.from_department_id');
        $this->join($query, 'locations', 'fl', 'fl.id = mi.from_location_id');
        $this->join($query, 'departments', 'td', 'td.id = m.to_department_id');
        $this->join($query, 'locations', 'tl', 'tl.id = m.to_location_id');
        $this->joinUser($query, 'u', 'u.id = m.requested_by');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('reference', 'Movement', 'm.reference'),
            new ReportColumn('status', 'Movement state', 'm.status', 'enum', groupable: true, options: $this->enumOptions(MovementStatus::class)),
            new ReportColumn('item_status', 'Asset result', 'mi.status', 'enum', groupable: true, options: $this->enumOptions(MovementItemStatus::class)),
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('asset', 'Asset', 'a.description'),
            new ReportColumn('from_department', 'From department', 'fd.name', groupable: true),
            new ReportColumn('from_location', 'From location', 'fl.name', groupable: true),
            new ReportColumn('to_department', 'To department', 'td.name', groupable: true),
            new ReportColumn('to_location', 'To location', 'tl.name', groupable: true),
            new ReportColumn('reason', 'Reason', 'm.reason'),
            new ReportColumn('planned_on', 'Planned', 'm.planned_on', 'date'),
            new ReportColumn('expected_arrival_on', 'Expected', 'm.expected_arrival_on', 'date'),
            new ReportColumn('received_at', 'Received', 'm.received_at', 'datetime'),
            new ReportColumn('requested_by', 'Requested by', 'u.name', groupable: true),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['m.reference', 'a.asset_number', 'a.description']),
            new ReportFilter('status', 'Movement state', 'enum', ['m.status'], $this->enumOptions(MovementStatus::class)),
            new ReportFilter('item_status', 'Asset result', 'enum', ['mi.status'], $this->enumOptions(MovementItemStatus::class)),
            new ReportFilter('planned_from', 'Planned from', 'from', ['m.planned_on']),
            new ReportFilter('planned_to', 'Planned to', 'to', ['m.planned_on']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['reference', 'status', 'asset_number', 'asset', 'from_location', 'to_location', 'planned_on', 'item_status'];
    }

    public function defaultSort(): array
    {
        return ['planned_on', 'desc'];
    }
}
