<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Enums\Permission;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class DisposalsReport extends ReportDefinition
{
    public function key(): string
    {
        return 'disposals';
    }

    public function label(): string
    {
        return 'Disposals';
    }

    public function description(): string
    {
        return 'Each disposal with its method, proceeds, carrying value and the gain or loss once it was carried out.';
    }

    public function section(): string
    {
        return 'Movement and condition';
    }

    public function viewPermission(): Permission
    {
        return Permission::DisposalsView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::DisposalsExport;
    }

    public function from(): string
    {
        return 'disposals as dp';
    }

    public function alias(): string
    {
        return 'dp';
    }

    public function idExpr(): string
    {
        return 'dp.id';
    }

    public function assetExpr(): ?string
    {
        return 'dp.asset_id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'assets', 'a', 'a.id = dp.asset_id', 'inner');
        $this->joinUser($query, 'u', 'u.id = dp.requested_by');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('reference', 'Disposal', 'dp.reference'),
            new ReportColumn('status', 'State', 'dp.status', 'enum', groupable: true, options: $this->enumOptions(DisposalStatus::class)),
            new ReportColumn('method', 'Method', 'dp.method', 'enum', groupable: true, options: $this->enumOptions(DisposalMethod::class)),
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('asset', 'Asset', 'a.description'),
            new ReportColumn('disposal_on', 'Disposal date', 'dp.disposal_on', 'date'),
            new ReportColumn('proceeds', 'Proceeds', 'dp.proceeds_cents', 'money', sums: true),
            new ReportColumn('carrying_value', 'Carrying value', 'dp.carrying_value_cents', 'money', sums: true),
            new ReportColumn('gain_loss', 'Gain or loss', 'dp.gain_loss_cents', 'money', sums: true),
            new ReportColumn('write_off', 'Write-off', 'case when dp.write_off then 1 else 0 end', 'bool', groupable: true),
            new ReportColumn('recipient', 'Recipient', 'dp.recipient'),
            new ReportColumn('reason', 'Reason', 'dp.reason'),
            new ReportColumn('requested_by', 'Requested by', 'u.name', groupable: true),
            new ReportColumn('completed_at', 'Carried out', 'dp.completed_at', 'datetime'),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['dp.reference', 'a.asset_number', 'a.description', 'dp.recipient']),
            new ReportFilter('status', 'State', 'enum', ['dp.status'], $this->enumOptions(DisposalStatus::class)),
            new ReportFilter('method', 'Method', 'enum', ['dp.method'], $this->enumOptions(DisposalMethod::class)),
            new ReportFilter('disposal_from', 'Disposal date from', 'from', ['dp.disposal_on']),
            new ReportFilter('disposal_to', 'Disposal date to', 'to', ['dp.disposal_on']),
            new ReportFilter('write_offs', 'Only write-offs', 'flag', [], [], 'dp.write_off'),
        ];
    }

    public function defaultColumns(): array
    {
        return ['reference', 'status', 'method', 'asset_number', 'asset', 'disposal_on', 'proceeds', 'gain_loss'];
    }

    public function defaultSort(): array
    {
        return ['disposal_on', 'desc'];
    }
}
