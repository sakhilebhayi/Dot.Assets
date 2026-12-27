<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\ImportBatch;
use App\Models\ImportSource;
use App\Models\Incident;
use App\Models\NotificationDelivery;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\SlaReview;
use App\Models\SupportCall;
use App\Models\User;
use App\Models\VerificationProject;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WorkOrder;
use App\Services\Governance\QuarterlyReviews;
use App\Services\Register\Settings;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;

/**
 * The only things automation can do (spec section 44). Every rule is one of these checks: a fixed question the platform asks of its own data on a schedule, and one
 * fixed answer, which is a notice to the people whose role covers that area. A check never changes the register, never approves or signs off anything and never runs
 * what a person typed: there is no expression, query, URL or script in a rule, only a key, a threshold and one number.
 *
 * The one check that makes something (the quarterly pack) makes a DRAFT review, which still has to be written up and signed off by people, and it only runs while the
 * person who switched it on still holds the right to generate reviews.
 */
class AutomationCatalogue
{
    public const DAILY = 'daily';

    public const WEEKLY = 'weekly';

    public const MONTHLY = 'monthly';

    public const QUARTERLY = 'quarterly';

    /**
     * @var array<string, array{label: string, every: string, what: string, audience: Permission, threshold: int, param: array{label: string, default: int, min: int, max: int}|null, makes_draft?: bool}>
     */
    public const CHECKS = [
        'failed_imports' => ['label' => 'Failed imports', 'every' => self::DAILY, 'what' => 'Tells the people who run imports when an import failed in the last day.', 'audience' => Permission::ImportsUpload, 'threshold' => 1, 'param' => null],
        'overdue_incidents' => ['label' => 'Incidents still open', 'every' => self::DAILY, 'what' => 'Tells the service desk about incidents that are still open after a number of days.', 'audience' => Permission::IncidentsManage, 'threshold' => 1, 'param' => ['label' => 'Open for more than (days)', 'default' => 3, 'min' => 1, 'max' => 365]],
        'sla_breaches' => ['label' => 'Service level breaches', 'every' => self::DAILY, 'what' => 'Tells the service desk about support calls that missed a service target in the last day.', 'audience' => Permission::SupportView, 'threshold' => 1, 'param' => null],
        'verification_progress' => ['label' => 'Verification behind schedule', 'every' => self::DAILY, 'what' => 'Tells verification managers about active projects past their end date.', 'audience' => Permission::VerificationManage, 'threshold' => 1, 'param' => null],
        'exception_report' => ['label' => 'Open reconciliation cases', 'every' => self::WEEKLY, 'what' => 'Weekly exception report: reconciliation cases still open, and how many are past their due date.', 'audience' => Permission::ReconciliationWork, 'threshold' => 1, 'param' => null],
        'management_summary' => ['label' => 'Management summary', 'every' => self::WEEKLY, 'what' => 'Weekly headline figures for the people who read dashboards: assets, open calls, overdue work, open cases.', 'audience' => Permission::ReportsView, 'threshold' => 0, 'param' => null],
        'stale_assets' => ['label' => 'Assets not seen for a long time', 'every' => self::WEEKLY, 'what' => 'Tells data owners how many assets have not been verified for a number of months (only once verification is in use).', 'audience' => Permission::QualityView, 'threshold' => 1, 'param' => ['label' => 'Not verified for (months)', 'default' => 12, 'min' => 1, 'max' => 120]],
        'support_utilisation' => ['label' => 'Support activity last month', 'every' => self::MONTHLY, 'what' => 'Monthly: calls opened and resolved the month before.', 'audience' => Permission::TimesheetsView, 'threshold' => 0, 'param' => null],
        'sla_report' => ['label' => 'Service level report', 'every' => self::MONTHLY, 'what' => 'Monthly: how many calls resolved the month before met their target.', 'audience' => Permission::ReviewsView, 'threshold' => 0, 'param' => null],
        'reconciliation_summary' => ['label' => 'Reconciliation summary', 'every' => self::MONTHLY, 'what' => 'Monthly: the newest reconciliation run and what is still open.', 'audience' => Permission::ReconciliationView, 'threshold' => 0, 'param' => null],
        'integrations_health' => ['label' => 'Integrations in trouble', 'every' => self::DAILY, 'what' => 'Tells the people who manage integrations about webhooks that were switched off, webhook deliveries that gave up, scheduled imports that failed, and text messages that did not send, in the last day.', 'audience' => Permission::IntegrationsManage, 'threshold' => 1, 'param' => null],
        'review_pack' => ['label' => 'Quarterly review draft', 'every' => self::QUARTERLY, 'what' => 'Makes the DRAFT SLA review for the quarter that just ended and tells the people who write it. Nothing is signed off.', 'audience' => Permission::ReviewsGenerate, 'threshold' => 0, 'param' => null, 'makes_draft' => true],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CHECKS);
    }

    public static function exists(string $key): bool
    {
        return isset(self::CHECKS[$key]);
    }

    /** The period a rule belongs to at this moment: a rule speaks at most once for each. */
    public static function period(string $every, CarbonImmutable $now): string
    {
        return match ($every) {
            self::DAILY => $now->format('Y-m-d'),
            self::WEEKLY => $now->format('o-\WW'),
            self::MONTHLY => $now->format('Y-m'),
            default => $now->format('Y').'-Q'.$now->quarter,
        };
    }

    /**
     * Ask one question of the organisation's own data (the caller has put the organisation in place). Read-only.
     *
     * @return array{found: int, summary: string, url: string}
     */
    public function evaluate(string $key, ?int $param, CarbonImmutable $now): array
    {
        return match ($key) {
            'failed_imports' => $this->failedImports($now),
            'overdue_incidents' => $this->overdueIncidents($param ?? 3, $now),
            'sla_breaches' => $this->slaBreaches($now),
            'verification_progress' => $this->verificationProgress($now),
            'exception_report' => $this->exceptionReport($now),
            'management_summary' => $this->managementSummary($now),
            'stale_assets' => $this->staleAssets($param, $now),
            'support_utilisation' => $this->supportUtilisation($now),
            'sla_report' => $this->slaReport($now),
            'reconciliation_summary' => $this->reconciliationSummary(),
            'integrations_health' => $this->integrationsHealth($now),
            'review_pack' => $this->reviewPack($now),
            default => throw new AutomationRefused('That check does not exist.'),
        };
    }

    /** The year and quarter that ended most recently. @return array{0: int, 1: int} */
    public static function lastQuarter(CarbonImmutable $now): array
    {
        $start = $now->startOfQuarter()->subDay();

        return [(int) $start->format('Y'), (int) $start->quarter];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function integrationsHealth(CarbonImmutable $now): array
    {
        $since = $now->subDay();
        $off = WebhookEndpoint::query()->where('active', false)->whereNotNull('disabled_reason')->where('updated_at', '>=', $since)->count();
        $gaveUp = WebhookDelivery::query()->where('status', 'failed')->where('event', '<>', 'ping')->where('updated_at', '>=', $since)->count();
        $sources = ImportSource::query()->where('last_status', 'failed')->where('last_run_at', '>=', $since)->count();
        $texts = NotificationDelivery::query()->where('organisation_id', CurrentOrganisation::id())->where('channel', 'sms')->where('status', 'failed')->where('created_at', '>=', $since)->count();
        $n = $off + $gaveUp + $sources + $texts;

        return ['found' => $n, 'summary' => $n === 0 ? 'Every integration worked in the last day.' : "{$off} webhooks switched off, {$gaveUp} deliveries given up, {$sources} import sources failed and {$texts} text messages failed in the last day.", 'url' => route('integrations.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function failedImports(CarbonImmutable $now): array
    {
        $n = ImportBatch::query()->where('status', 'failed')->where('updated_at', '>=', $now->subDay())->count();

        return ['found' => $n, 'summary' => $n === 1 ? 'One import failed in the last day.' : "{$n} imports failed in the last day.", 'url' => route('imports.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function overdueIncidents(int $days, CarbonImmutable $now): array
    {
        $n = Incident::query()->whereIn('status', ['open', 'mitigated'])->where('declared_at', '<', $now->subDays($days))->count();

        return ['found' => $n, 'summary' => ($n === 1 ? 'One incident has' : "{$n} incidents have").' been open for more than '.$days.($days === 1 ? ' day.' : ' days.'), 'url' => route('incidents.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function slaBreaches(CarbonImmutable $now): array
    {
        $since = $now->subDay();
        $n = SupportCall::query()->where(fn ($q) => $q->where('response_breached_at', '>=', $since)->orWhere('resolution_breached_at', '>=', $since))->count();

        return ['found' => $n, 'summary' => ($n === 1 ? 'One support call' : "{$n} support calls").' missed a service target in the last day.', 'url' => route('support.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function verificationProgress(CarbonImmutable $now): array
    {
        $n = VerificationProject::query()->where('status', 'active')->where('period_end', '<', $now->toDateString())->count();

        return ['found' => $n, 'summary' => ($n === 1 ? 'One active verification project is' : "{$n} active verification projects are").' past '.($n === 1 ? 'its' : 'their').' end date.', 'url' => route('verification.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function exceptionReport(CarbonImmutable $now): array
    {
        $open = ReconciliationException::query()->whereIn('status', ['open', 'proposed']);
        $n = (clone $open)->count();
        $late = (clone $open)->whereNotNull('due_on')->where('due_on', '<', $now->toDateString())->count();

        return ['found' => $n, 'summary' => ($n === 1 ? 'One reconciliation case is' : "{$n} reconciliation cases are").' open, '.$late.' past their due date.', 'url' => route('reconciliation.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function managementSummary(CarbonImmutable $now): array
    {
        $assets = Asset::query()->notArchived()->count();
        $calls = SupportCall::query()->whereNotIn('status', ['resolved', 'closed', 'cancelled'])->count();
        $work = WorkOrder::query()->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS])->where('due_on', '<', $now->toDateString())->count();
        $cases = ReconciliationException::query()->whereIn('status', ['open', 'proposed'])->count();

        return ['found' => $assets, 'summary' => "{$assets} assets in the register, {$calls} open support calls, {$work} overdue work orders, {$cases} open reconciliation cases.", 'url' => route('dashboards.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function staleAssets(?int $months, CarbonImmutable $now): array
    {
        $months ??= app(Settings::class)->current()->stale_verification_months;

        // Once nobody has scanned anything, every asset would be "stale": that is not news, so the check stays quiet until verification is in use.
        if (! Asset::query()->whereNotNull('last_verified_at')->exists()) {
            return ['found' => 0, 'summary' => 'Verification is not in use yet.', 'url' => route('quality.index')];
        }

        $n = Asset::query()->notArchived()->where(fn ($q) => $q->whereNull('last_verified_at')->orWhere('last_verified_at', '<', $now->subMonths($months)))->count();

        return ['found' => $n, 'summary' => ($n === 1 ? 'One asset has' : "{$n} assets have").' not been verified for '.$months.' months.', 'url' => route('quality.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function supportUtilisation(CarbonImmutable $now): array
    {
        [$from, $to] = [$now->subMonthNoOverflow()->startOfMonth(), $now->startOfMonth()];
        $opened = SupportCall::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        $resolved = SupportCall::query()->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to)->count();

        return ['found' => $opened, 'summary' => $from->format('F Y').": {$opened} calls opened, {$resolved} resolved.", 'url' => route('timesheets.team')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function slaReport(CarbonImmutable $now): array
    {
        [$from, $to] = [$now->subMonthNoOverflow()->startOfMonth(), $now->startOfMonth()];
        $resolved = SupportCall::query()->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to);
        $total = (clone $resolved)->count();
        $met = (clone $resolved)->whereNull('resolution_breached_at')->count();
        $percent = $total === 0 ? null : (int) round($met * 100 / $total);

        return ['found' => $total, 'summary' => $from->format('F Y').': '.($percent === null ? 'no call was resolved.' : "{$met} of {$total} resolved calls met their target ({$percent}%)."), 'url' => route('reviews.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function reconciliationSummary(): array
    {
        $run = ReconciliationRun::query()->whereIn('status', ['completed', 'approved'])->orderByDesc('id')->first();
        $open = ReconciliationException::query()->whereIn('status', ['open', 'proposed'])->count();

        return ['found' => $open, 'summary' => $run === null ? 'No reconciliation run has finished yet.' : "The newest finished run is {$run->period_start->format('j M Y')} to {$run->period_end->format('j M Y')}; {$open} cases are still open.", 'url' => route('reconciliation.index')];
    }

    /** @return array{found: int, summary: string, url: string} */
    private function reviewPack(CarbonImmutable $now): array
    {
        [$year, $quarter] = self::lastQuarter($now);
        $exists = SlaReview::query()->where('year', $year)->where('quarter', $quarter)->exists();

        return ['found' => $exists ? 0 : 1, 'summary' => $exists ? "The review for Q{$quarter} {$year} already exists." : "The draft review for Q{$quarter} {$year} is ready to be written up.", 'url' => route('reviews.index')];
    }

    /** Makes the draft the quarterly pack stands for. Only called for a real run, by a person who may generate reviews. */
    public function makeDraft(User $actor, CarbonImmutable $now): ?SlaReview
    {
        [$year, $quarter] = self::lastQuarter($now);

        if (SlaReview::query()->where('year', $year)->where('quarter', $quarter)->exists()) {
            return null;
        }

        return app(QuarterlyReviews::class)->generate($actor, $year, $quarter, $now);
    }
}
