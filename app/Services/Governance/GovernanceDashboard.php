<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\ChangeOutcome;
use App\Enums\ChangeStatus;
use App\Models\AuditEntry;
use App\Models\ChangeRequest;
use App\Models\ReconciliationException;
use App\Models\SlaContract;
use App\Models\VerificationProject;
use App\Services\Quality\DataQuality;
use App\Services\Support\SupportMonitor;
use App\Services\Verification\VerificationReport;
use Carbon\CarbonImmutable;

/**
 * The executive governance dashboard (spec section 40): a handful of figures, every one counted from the real records, each with the page that explains it.
 * A figure with nothing behind it is null and the page says so; nothing is estimated.
 */
class GovernanceDashboard
{
    public function __construct(private readonly SupportMonitor $monitor, private readonly VerificationReport $verification, private readonly DataQuality $quality, private readonly Contracts $contracts) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $today = $now->toDateString();

        $open = ReconciliationException::query()->whereIn('status', ['open', 'proposed']);
        $service = $this->monitor->summary(90, $now)['compliance'];

        $project = VerificationProject::query()->whereIn('status', ['active', 'closed'])->orderByDesc('id')->first();
        $verified = $project === null ? null : ['project' => $project, 'counts' => $this->verification->counts($project)];

        $since = $now->subDays(90);
        $reviewed = ChangeRequest::query()->whereNotNull('outcome')->where('reviewed_at', '>=', $since);
        $reviewedCount = (clone $reviewed)->count();
        $good = (clone $reviewed)->whereIn('outcome', [ChangeOutcome::Successful->value, ChangeOutcome::SuccessfulIssues->value])->count();

        $verifiedAudit = AuditEntry::query()->where('action', 'audit.verified')->orderByDesc('id')->first();
        $quality = $this->quality->run();

        return [
            'exceptions' => ['open' => (clone $open)->count(), 'overdue' => (clone $open)->whereNotNull('due_on')->where('due_on', '<', $today)->count()],
            'verification' => $verified,
            'sla' => ['response_percent' => $service['response_percent'], 'resolution_percent' => $service['resolution_percent'], 'target' => $service['target'], 'measured' => $service['total'], 'days' => 90],
            'changes' => [
                'reviewed' => $reviewedCount, 'successful' => $good, 'percent' => $reviewedCount === 0 ? null : (int) round(100 * $good / $reviewedCount),
                'failed' => (clone $reviewed)->whereIn('outcome', [ChangeOutcome::Failed->value, ChangeOutcome::RolledBack->value])->count(),
                'waiting' => ChangeRequest::query()->where('status', ChangeStatus::Submitted->value)->count(),
                'open' => ChangeRequest::query()->whereNotIn('status', [ChangeStatus::Closed->value, ChangeStatus::Cancelled->value, ChangeStatus::Rejected->value])->count(),
            ],
            'audit' => $verifiedAudit === null ? null : ['ok' => ($verifiedAudit->afterValues()['ok'] ?? '0') === '1', 'checked' => (int) ($verifiedAudit->afterValues()['checked'] ?? 0), 'at' => CarbonImmutable::parse($verifiedAudit->created_at, 'UTC')],
            'quality' => ['score' => $quality['score'], 'assets' => $quality['assets']],
            'renewals' => $this->contracts->renewalsDue($now->startOfDay())->count(),
            'contracts_active' => SlaContract::query()->where('status', 'active')->count(),
        ];
    }
}
