<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\Permission;
use App\Enums\SupportCategory;
use App\Enums\SupportKind;
use App\Enums\SupportPriority;
use App\Enums\SupportStatus;
use App\Models\Department;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

class SupportReport extends ReportDefinition
{
    public function key(): string
    {
        return 'support';
    }

    public function label(): string
    {
        return 'Support calls and service levels';
    }

    public function description(): string
    {
        return 'Every call with its priority, who has it, when it was answered and fixed, and whether either target was missed.';
    }

    public function section(): string
    {
        return 'Support and service';
    }

    public function viewPermission(): Permission
    {
        return Permission::SupportView;
    }

    public function exportPermission(): ?Permission
    {
        return Permission::SupportExport;
    }

    public function from(): string
    {
        return 'support_calls as sc';
    }

    public function alias(): string
    {
        return 'sc';
    }

    public function idExpr(): string
    {
        return 'sc.id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'departments', 'd', 'd.id = sc.department_id');
        $this->joinUser($query, 'r', 'r.id = sc.requester_id');
        $this->joinUser($query, 'ag', 'ag.id = sc.assigned_to');
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('reference', 'Call', 'sc.reference'),
            new ReportColumn('title', 'Title', 'sc.title'),
            new ReportColumn('kind', 'Kind', 'sc.kind', 'enum', groupable: true, options: $this->enumOptions(SupportKind::class)),
            new ReportColumn('category', 'Category', 'sc.category', 'enum', groupable: true, options: $this->enumOptions(SupportCategory::class)),
            new ReportColumn('priority', 'Priority', 'sc.priority', 'enum', groupable: true, options: $this->enumOptions(SupportPriority::class)),
            new ReportColumn('status', 'State', 'sc.status', 'enum', groupable: true, options: $this->enumOptions(SupportStatus::class)),
            new ReportColumn('line', 'Support line', 'sc.line', 'number', groupable: true),
            new ReportColumn('requester', 'Logged by', 'r.name', groupable: true),
            new ReportColumn('assigned_to', 'Assigned to', 'ag.name', groupable: true),
            new ReportColumn('department', 'Department', 'd.name', groupable: true),
            new ReportColumn('logged_at', 'Logged', 'sc.created_at', 'datetime'),
            new ReportColumn('responded_at', 'Answered', 'sc.responded_at', 'datetime'),
            new ReportColumn('resolved_at', 'Fixed', 'sc.resolved_at', 'datetime'),
            new ReportColumn('closed_at', 'Closed', 'sc.closed_at', 'datetime'),
            new ReportColumn('response_missed', 'Answer target missed', 'case when sc.response_breached_at is not null then 1 else 0 end', 'bool', groupable: true),
            new ReportColumn('resolution_missed', 'Fix target missed', 'case when sc.resolution_breached_at is not null then 1 else 0 end', 'bool', groupable: true),
            new ReportColumn('escalations', 'Escalations', 'sc.escalation_count', 'number', sums: true),
            new ReportColumn('reopened', 'Reopened', 'sc.reopen_count', 'number', sums: true),
            new ReportColumn('rating', 'Rating (1 to 5)', 'sc.satisfaction', 'number', groupable: true),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['sc.reference', 'sc.title']),
            new ReportFilter('kind', 'Kind', 'enum', ['sc.kind'], $this->enumOptions(SupportKind::class)),
            new ReportFilter('category', 'Category', 'enum', ['sc.category'], $this->enumOptions(SupportCategory::class)),
            new ReportFilter('priority', 'Priority', 'enum', ['sc.priority'], $this->enumOptions(SupportPriority::class)),
            new ReportFilter('status', 'State', 'enum', ['sc.status'], $this->enumOptions(SupportStatus::class)),
            new ReportFilter('department', 'Department', 'enum', ['sc.department_id'], Department::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all()),
            new ReportFilter('logged_from', 'Logged from', 'from', ['sc.created_at']),
            new ReportFilter('logged_to', 'Logged to', 'to', ['sc.created_at']),
            new ReportFilter('missed', 'Only calls that missed a target', 'flag', [], [], 'sc.response_breached_at is not null or sc.resolution_breached_at is not null'),
        ];
    }

    public function defaultColumns(): array
    {
        return ['reference', 'title', 'priority', 'status', 'assigned_to', 'logged_at', 'response_missed', 'resolution_missed'];
    }

    public function defaultSort(): array
    {
        return ['logged_at', 'desc'];
    }
}
