<?php

declare(strict_types=1);

namespace App\Services\Reports\Catalogue;

use App\Enums\Permission;
use App\Enums\VerificationOutcome;
use App\Models\VerificationProject;
use App\Services\Reports\ReportColumn;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportFilter;
use Illuminate\Database\Query\Builder;

/** One row per scan result. Only the current result of an asset in a project is listed, unless the history is asked for. */
class VerificationReport extends ReportDefinition
{
    public function key(): string
    {
        return 'verification';
    }

    public function label(): string
    {
        return 'Verification results';
    }

    public function description(): string
    {
        return 'What each scan found: present, not found, moved, or not in the register. Only the latest result for an asset in a project is listed unless you tick the history box.';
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
        return 'verification_records as vr';
    }

    public function alias(): string
    {
        return 'vr';
    }

    public function idExpr(): string
    {
        return 'vr.id';
    }

    public function assetExpr(): ?string
    {
        return 'vr.asset_id';
    }

    public function joins(Builder $query): void
    {
        $this->join($query, 'verification_projects', 'vp', 'vp.id = vr.project_id', 'inner');
        $this->join($query, 'assets', 'a', 'a.id = vr.asset_id');
        $this->join($query, 'locations', 'l', 'l.id = vr.location_id');
        $this->joinUser($query, 'u', 'u.id = vr.verified_by');
    }

    public function baseCondition(Builder $query, array $filters): void
    {
        if (! isset($filters['history'])) {
            $query->whereRaw('vr.is_current');
        }
    }

    protected function defineColumns(): array
    {
        return [
            new ReportColumn('project', 'Project', 'vp.name', groupable: true),
            new ReportColumn('outcome', 'Result', 'vr.outcome', 'enum', groupable: true, options: $this->enumOptions(VerificationOutcome::class)),
            new ReportColumn('asset_number', 'Asset number', 'a.asset_number'),
            new ReportColumn('asset', 'Asset', 'a.description'),
            new ReportColumn('scanned_code', 'Scanned code', 'vr.scanned_code'),
            new ReportColumn('location', 'Seen at', 'l.name', groupable: true),
            new ReportColumn('observed_condition', 'Condition seen', 'vr.observed_condition', groupable: true),
            new ReportColumn('verified_by', 'Verified by', 'u.name', groupable: true),
            new ReportColumn('verified_at', 'Verified', 'vr.verified_at', 'datetime'),
            new ReportColumn('notes', 'Notes', 'vr.notes'),
        ];
    }

    protected function defineFilters(): array
    {
        return [
            new ReportFilter('q', 'Search', 'text', ['a.asset_number', 'a.description', 'vr.scanned_code']),
            new ReportFilter('project', 'Project', 'enum', ['vr.project_id'], VerificationProject::query()->orderByDesc('id')->limit(200)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all()),
            new ReportFilter('outcome', 'Result', 'enum', ['vr.outcome'], $this->enumOptions(VerificationOutcome::class)),
            new ReportFilter('verified_from', 'Verified from', 'from', ['vr.verified_at']),
            new ReportFilter('verified_to', 'Verified to', 'to', ['vr.verified_at']),
            new ReportFilter('history', 'Include earlier results', 'flag'),
        ];
    }

    public function defaultColumns(): array
    {
        return ['project', 'outcome', 'asset_number', 'asset', 'location', 'verified_by', 'verified_at'];
    }

    public function defaultSort(): array
    {
        return ['verified_at', 'desc'];
    }
}
