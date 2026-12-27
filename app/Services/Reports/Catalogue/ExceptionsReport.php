<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\ExceptionStatus;
use App\Enums\Permission;
use App\Enums\ReconClass;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class ExceptionsReport extends ReportDefinition
{
    public function key(): string
    {
        return 'exceptions';
    }

    public function label(): string
    {
        return 'Reconciliation exceptions';
    }

    public function description(): string
    {
        return 'Every difference a reconciliation run found between the register and the books, with its owner, due date and how it ended. A re-run makes a new version, so filter by run when you want one.';
    }

    public function section(): string
    {
        return 'Reconciliation';
    }

    public function viewPermission(): Permission
    {
        return Permission::ReconciliationView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::ReconciliationExport;
    }

    public function from(): string
    {
        return 'reconciliation_exceptions as rx';
    }

    public function alias(): string
    {
        return 'rx';
    }

    public function idExpr(): string
    {
        return 'rx.id';
    }

    public function assetExpr(): ?string
    {
        return 'rx.asset_id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'reconciliation_runs', 'rr', 'rr.id = rx.run_id', 'inner');
        $this->joinUser($query, 'o', 'o.id = rx.owner_id');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('number', 'Case', 'rx.number', 'number'),
            new ReportColumn('class', 'Difference', 'rx.class', 'enum', groupable: true, options: $this->enumOptions(ReconClass::class)),
            new ReportColumn('status', 'State', 'rx.status', 'enum', groupable: true, options: $this->enumOptions(ExceptionStatus::class)),
            new ReportColumn('asset_number', 'Asset number', 'rx.asset_number'),
            new ReportColumn('register_value', 'Register', 'rx.register_cents', 'money', sums: true),
            new ReportColumn('finance_value', 'Books', 'rx.finance_cents', 'money', sums: true),
            new ReportColumn('difference', 'Difference', 'rx.difference_cents', 'money', sums: true),
            new ReportColumn('owner', 'Owner', 'o.name', groupable: true),
            new ReportColumn('due_on', 'Due', 'rx.due_on', 'date'),
            new ReportColumn('period_end', 'Run period ends', 'rr.period_end', 'date', groupable: true),
            new ReportColumn('run', 'Run', 'rr.id', 'number', groupable: true),
            new ReportColumn('addition', 'New asset', 'case when rx.is_addition then 1 else 0 end', 'bool', groupable: true),
            new ReportColumn('decided_at', 'Decided', 'rx.decided_at', 'datetime'),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['rx.asset_number']),
            new ReportFilter('class', 'Difference', 'enum', ['rx.class'], $this->enumOptions(ReconClass::class)),
            new ReportFilter('status', 'State', 'enum', ['rx.status'], $this->enumOptions(ExceptionStatus::class)),
            new ReportFilter('due_from', 'Due from', 'from', ['rx.due_on']),
            new ReportFilter('due_to', 'Due to', 'to', ['rx.due_on']),
            new ReportFilter('overdue', 'Only those past their due date and still open', 'flag', [], [], "rx.due_on < '".now()->toDateString()."' and rx.status in ('open','proposed')"),
        ];
    }

    public function defaultColumns(): array
    {
        return ['number', 'class', 'status', 'asset_number', 'difference', 'owner', 'due_on'];
    }

    public function defaultSort(): array
    {
        return ['number', 'desc'];
    }
}
