<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\Permission;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

/** The audit trail as a report. The recorded before and after values are left out: this lists who did what to what, and when. */
class AuditReport extends ReportDefinition
{
    public function key(): string
    {
        return 'audit';
    }

    public function label(): string
    {
        return 'Audit trail';
    }

    public function description(): string
    {
        return 'Who did what to which record, and when, from the tamper-evident trail. The recorded before and after values stay on the audit page.';
    }

    public function section(): string
    {
        return 'Audit';
    }

    public function viewPermission(): Permission
    {
        return Permission::AuditView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::AuditExport;
    }

    public function from(): string
    {
        return 'audit_entries as ae';
    }

    public function alias(): string
    {
        return 'ae';
    }

    public function idExpr(): string
    {
        return 'ae.id';
    }

    public function joins(Builder $query): void
    {
        $this->joinUser($query, 'u', 'u.id = ae.actor_id');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('at', 'When', 'ae.created_at', 'datetime'),
            new ReportColumn('actor', 'Who', 'u.name', groupable: true),
            new ReportColumn('action', 'Action', 'ae.action', groupable: true),
            new ReportColumn('subject', 'Record kind', 'ae.subject_type', groupable: true),
            new ReportColumn('subject_id', 'Record number', 'ae.subject_id', 'number'),
            new ReportColumn('reason', 'Reason', 'ae.reason'),
            new ReportColumn('source', 'Source', 'ae.source', groupable: true),
            new ReportColumn('approval', 'Approval', 'ae.approval_status', groupable: true),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['ae.action', 'ae.subject_type', 'u.name', 'ae.reason']),
            new ReportFilter('from', 'From', 'from', ['ae.created_at']),
            new ReportFilter('to', 'To', 'to', ['ae.created_at']),
        ];
    }

    public function defaultColumns(): array
    {
        return ['at', 'actor', 'action', 'subject', 'subject_id', 'source'];
    }

    public function defaultSort(): array
    {
        return ['at', 'desc'];
    }
}
