<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Reports\Catalogue\AssetsReport;
use App\Services\Reports\Catalogue\AuditReport;
use App\Services\Reports\Catalogue\ChangesReport;
use App\Services\Reports\Catalogue\ConditionReport;
use App\Services\Reports\Catalogue\DiscrepanciesReport;
use App\Services\Reports\Catalogue\DisposalsReport;
use App\Services\Reports\Catalogue\ExceptionsReport;
use App\Services\Reports\Catalogue\MovementsReport;
use App\Services\Reports\Catalogue\QualityReport;
use App\Services\Reports\Catalogue\ReleasesReport;
use App\Services\Reports\Catalogue\SupportReport;
use App\Services\Reports\Catalogue\TimesheetsReport;
use App\Services\Reports\Catalogue\VerificationReport;

/**
 * Every report there is, as code. A report that is not listed here cannot be run, whatever a request names.
 */
class ReportCatalogue
{
    /** @var array<string, ReportDefinition>|null */
    private ?array $all = null;

    public function __construct(private readonly ReportRunner $runner) {}

    /** @return array<string, ReportDefinition> */
    public function all(): array
    {
        if ($this->all === null) {
            $this->all = [];

            foreach ([
                new AssetsReport, new QualityReport, new MovementsReport, new ConditionReport, new DisposalsReport, new VerificationReport, new DiscrepanciesReport,
                new ExceptionsReport, new SupportReport, new TimesheetsReport, new ChangesReport, new ReleasesReport, new AuditReport,
            ] as $report) {
                $this->all[$report->key()] = $report;
            }
        }

        return $this->all;
    }

    public function find(string $key): ?ReportDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * The reports this person may run, by section.
     *
     * @return array<string, list<ReportDefinition>>
     */
    public function availableTo(User $user): array
    {
        $sections = [];

        foreach ($this->all() as $report) {
            if ($this->runner->canRun($user, $report)) {
                $sections[$report->section()][] = $report;
            }
        }

        return $sections;
    }
}
