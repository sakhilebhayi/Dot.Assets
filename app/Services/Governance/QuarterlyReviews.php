<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\ContractStatus;
use App\Enums\ReviewStatus;
use App\Models\Incident;
use App\Models\Problem;
use App\Models\SlaContract;
use App\Models\SlaReview;
use App\Models\SupportCalendar;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Operations\Availability;
use App\Services\Support\SupportDefaults;
use App\Services\Support\SupportNumbers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The quarterly SLA review (spec section 39). The figures are counted from the real calls, incidents, problems, ratings and contracts of the quarter, once, and
 * stored: they never change afterwards (a database trigger enforces it). People then write the narrative while it is a draft, and an executive signs it off,
 * after which nothing changes. Generating a quarter again makes a new version; a quarter whose review is signed off is final. The quarter is cut in the
 * organisation's own time zone (the support calendar's). Availability has no source yet (P9) and is reported as such, never invented.
 */
class QuarterlyReviews
{
    /** The sections of the narrative, in the order they are read. */
    public const SECTIONS = ['summary' => 'Summary', 'achievements' => 'What went well', 'concerns' => 'What worries us', 'actions' => 'What will be done'];

    public function __construct(
        private readonly SupportNumbers $numbers, private readonly SupportDefaults $support, private readonly Contracts $contracts, private readonly ApprovalGuard $guard,
        private readonly AuditLog $audit, private readonly Availability $availability,
    ) {}

    /** @return array{start: CarbonImmutable, end: CarbonImmutable, timezone: string} the quarter in the organisation's time zone (end is the first instant after it) */
    public function period(int $year, int $quarter): array
    {
        $this->support->ensure();
        $timezone = SupportCalendar::query()->value('timezone') ?: 'Africa/Johannesburg';
        $start = CarbonImmutable::create($year, ($quarter - 1) * 3 + 1, 1, 0, 0, 0, $timezone);

        return ['start' => $start, 'end' => $start->addMonths(3), 'timezone' => $timezone];
    }

    /**
     * @return array<string, mixed>
     */
    public function compute(int $year, int $quarter): array
    {
        $now = CarbonImmutable::now();
        $period = $this->period($year, $quarter);
        $figures = $this->figures($period['start'], $period['end']);

        $previousYear = $quarter === 1 ? $year - 1 : $year;
        $previousQuarter = $quarter === 1 ? 4 : $quarter - 1;
        $before = $this->period($previousYear, $previousQuarter);
        $earlier = $this->figures($before['start'], $before['end']);

        $trend = [];

        foreach (['calls' => 'total', 'response_percent' => 'response_percent', 'resolution_percent' => 'resolution_percent', 'breaches' => 'breaches', 'satisfaction' => 'satisfaction_average'] as $key => $field) {
            $now_ = $figures['service'][$field] ?? $figures['calls'][$field] ?? $figures['satisfaction'][$field] ?? null;
            $then = $earlier['service'][$field] ?? $earlier['calls'][$field] ?? $earlier['satisfaction'][$field] ?? null;
            $trend[$key] = ['now' => $now_, 'before' => $then, 'change' => $now_ !== null && $then !== null ? round($now_ - $then, 1) : null];
        }

        // Availability comes from the heartbeats and outages on record (P9). With no heartbeat in the quarter there is no figure, and none is invented.
        $up = $this->availability->figure($period['start']->utc(), $period['end']->utc());
        $upBefore = $this->availability->figure($before['start']->utc(), $before['end']->utc());
        $trend['availability'] = ['now' => $up['percent'], 'before' => $upBefore['percent'], 'change' => $up['percent'] !== null && $upBefore['percent'] !== null ? round($up['percent'] - $upBefore['percent'], 3) : null];
        $attained = ['response' => $figures['service']['response_percent'], 'resolution' => $figures['service']['resolution_percent'], 'availability' => $up['percent']];
        $contracts = [];

        foreach (SlaContract::query()->whereIn('status', [ContractStatus::Active->value, ContractStatus::Expired->value])->where('starts_on', '<', $period['end']->toDateString())->where('ends_on', '>=', $period['start']->toDateString())->orderBy('reference')->limit(50)->get() as $contract) {
            $contracts[] = ['reference' => $contract->reference, 'vendor' => $contract->vendor, 'title' => $contract->title, 'monthly_fee_cents' => $contract->monthly_fee_cents, 'lines' => $this->contracts->credits($contract, $attained)];
        }

        return [
            'year' => $year, 'quarter' => $quarter, 'from' => $period['start']->toDateString(), 'to' => $period['end']->subDay()->toDateString(), 'timezone' => $period['timezone'], 'computed_at' => $now->toIso8601String(),
            'previous' => ['year' => $previousYear, 'quarter' => $previousQuarter],
            'calls' => $figures['calls'], 'service' => $figures['service'], 'incidents' => $figures['incidents'], 'problems' => $figures['problems'], 'satisfaction' => $figures['satisfaction'],
            'availability' => [
                'percent' => $up['percent'], 'downtime_minutes' => $up['downtime_minutes'], 'planned_minutes' => $up['planned_minutes'], 'since' => $up['since']?->toDateString(),
                'note' => $up['percent'] === null ? 'No heartbeat was recorded in this quarter, so availability is not claimed.' : 'Counted from the heartbeats and outages on record; planned outages are taken out of both sides of the sum.',
            ],
            'trend' => $trend, 'contracts' => $contracts,
        ];
    }

    /**
     * @throws GovernanceRefused
     */
    public function generate(User $actor, int $year, int $quarter, ?CarbonImmutable $now = null): SlaReview
    {
        $now ??= CarbonImmutable::now();

        if ($quarter < 1 || $quarter > 4 || $year < 2020 || $year > 2100) {
            throw new GovernanceRefused('Choose a year and a quarter (1 to 4).');
        }

        $period = $this->period($year, $quarter);

        if ($period['end']->greaterThan($now)) {
            throw new GovernanceRefused('That quarter has not ended yet. A review is made once it has.');
        }

        $metrics = $this->compute($year, $quarter);

        return DB::transaction(function () use ($actor, $year, $quarter, $period, $metrics, $now): SlaReview {
            if (SlaReview::query()->where('year', $year)->where('quarter', $quarter)->where('status', ReviewStatus::SignedOff->value)->exists()) {
                throw new GovernanceRefused('The review of that quarter is signed off and final.');
            }

            $version = ((int) SlaReview::query()->where('year', $year)->where('quarter', $quarter)->max('version')) + 1;
            $review = SlaReview::query()->create([
                'reference' => $this->numbers->next(SupportNumbers::REVIEW), 'year' => $year, 'quarter' => $quarter, 'version' => $version, 'status' => ReviewStatus::Draft,
                'period_start' => $period['start']->toDateString(), 'period_end' => $period['end']->subDay()->toDateString(), 'metrics' => $metrics,
                'narrative' => array_fill_keys(array_keys(self::SECTIONS), ''), 'generated_by' => $actor->getKey(), 'generated_at' => $now,
            ]);
            $this->audit->record('review.generated', ['subject' => $review, 'actor' => $actor, 'after' => ['reference' => $review->reference, 'year' => $year, 'quarter' => $quarter, 'version' => $version]]);

            return $review;
        });
    }

    /**
     * @param  array<string, string|null>  $sections
     *
     * @throws GovernanceRefused
     */
    public function writeNarrative(SlaReview $review, User $actor, array $sections): SlaReview
    {
        return DB::transaction(function () use ($review, $actor, $sections): SlaReview {
            $locked = SlaReview::query()->lockForUpdate()->findOrFail($review->getKey());

            if ($locked->status !== ReviewStatus::Draft) {
                throw new GovernanceRefused('A signed-off review cannot change.');
            }

            $narrative = $locked->narrative;

            foreach (array_keys(self::SECTIONS) as $key) {
                if (array_key_exists($key, $sections)) {
                    $narrative[$key] = mb_substr(trim((string) $sections[$key]), 0, 5000);
                }
            }

            $locked->forceFill(['narrative' => $narrative])->save();
            $this->audit->record('review.written', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference]]);

            return $locked->refresh();
        });
    }

    /**
     * Sign the review off. Not the person who generated it, and only once the summary is written.
     *
     * @throws GovernanceRefused
     */
    public function signOff(SlaReview $review, User $actor): SlaReview
    {
        return DB::transaction(function () use ($review, $actor): SlaReview {
            $locked = SlaReview::query()->lockForUpdate()->findOrFail($review->getKey());

            if ($locked->status !== ReviewStatus::Draft) {
                throw new GovernanceRefused('This review is already signed off.');
            }

            try {
                $this->guard->assertDifferentPeople($locked->generated_by, $actor->getKey(), 'review');
            } catch (ApprovalRefused $e) {
                throw new GovernanceRefused($e->getMessage());
            }

            if (trim((string) ($locked->narrative['summary'] ?? '')) === '') {
                throw new GovernanceRefused('Write the summary before the review is signed off.');
            }

            $locked->forceFill(['status' => ReviewStatus::SignedOff, 'signed_off_by' => $actor->getKey(), 'signed_off_at' => CarbonImmutable::now()])->save();
            $this->audit->record('review.signed_off', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference, 'year' => $locked->year, 'quarter' => $locked->quarter, 'version' => $locked->version], 'approval_status' => 'approved']);

            return $locked->refresh();
        });
    }

    /**
     * @return array{calls: array<string, mixed>, service: array<string, mixed>, incidents: array<string, mixed>, problems: array<string, mixed>, satisfaction: array<string, mixed>}
     */
    private function figures(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $from = $start->utc();
        $to = $end->utc();
        $made = fn () => SupportCall::query()->where('created_at', '>=', $from)->where('created_at', '<', $to);
        $finished = fn () => SupportCall::query()->whereNotNull('resolved_at')->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to)->whereNotNull('resolution_due_at');

        $measured = $finished()->count();
        $responseMet = $finished()->whereNotNull('responded_at')->whereColumn('responded_at', '<=', 'response_due_at')->count();
        $resolutionMet = $finished()->whereColumn('resolved_at', '<=', 'resolution_due_at')->count();
        $responseBreaches = SupportCall::query()->where('response_breached_at', '>=', $from)->where('response_breached_at', '<', $to)->count();
        $resolutionBreaches = SupportCall::query()->where('resolution_breached_at', '>=', $from)->where('resolution_breached_at', '<', $to)->count();

        $rated = SupportCall::query()->whereNotNull('satisfaction')->where('satisfaction_at', '>=', $from)->where('satisfaction_at', '<', $to);
        $distribution = (clone $rated)->selectRaw('satisfaction, count(*) as n')->groupBy('satisfaction')->pluck('n', 'satisfaction')->map(fn ($n) => (int) $n)->all();
        $ratedCount = array_sum($distribution);
        $sum = 0;

        foreach ($distribution as $score => $n) {
            $sum += $score * $n;
        }

        $resolvedIncidents = Incident::query()->whereNotNull('resolved_at')->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to)->limit(1000)->get(['declared_at', 'resolved_at']);
        $hours = $resolvedIncidents->isEmpty() ? null : round($resolvedIncidents->avg(fn (Incident $i) => $i->declared_at->diffInMinutes($i->resolved_at) / 60), 1);

        return [
            'calls' => [
                'total' => $made()->count(),
                'by_kind' => $made()->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->map(fn ($n) => (int) $n)->all(),
                'by_priority' => $made()->selectRaw('priority, count(*) as n')->groupBy('priority')->pluck('n', 'priority')->map(fn ($n) => (int) $n)->all(),
                'escalations' => (int) $made()->sum('escalation_count'), 'reopened' => (int) $made()->sum('reopen_count'),
            ],
            'service' => [
                'measured' => $measured, 'response_met' => $responseMet, 'resolution_met' => $resolutionMet,
                'response_percent' => $measured === 0 ? null : round(100 * $responseMet / $measured, 1), 'resolution_percent' => $measured === 0 ? null : round(100 * $resolutionMet / $measured, 1),
                'response_breaches' => $responseBreaches, 'resolution_breaches' => $resolutionBreaches, 'breaches' => $responseBreaches + $resolutionBreaches,
            ],
            'incidents' => [
                'declared' => Incident::query()->where('declared_at', '>=', $from)->where('declared_at', '<', $to)->count(), 'resolved' => $resolvedIncidents->count(), 'mean_hours_to_resolve' => $hours,
                'by_severity' => Incident::query()->where('declared_at', '>=', $from)->where('declared_at', '<', $to)->selectRaw('severity, count(*) as n')->groupBy('severity')->pluck('n', 'severity')->map(fn ($n) => (int) $n)->all(),
            ],
            'problems' => [
                'opened' => Problem::query()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
                'resolved' => Problem::query()->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to)->count(),
                'known_errors' => Problem::query()->where('known_error_at', '>=', $from)->where('known_error_at', '<', $to)->count(),
            ],
            'satisfaction' => ['rated' => $ratedCount, 'satisfaction_average' => $ratedCount === 0 ? null : round($sum / $ratedCount, 2), 'distribution' => $distribution],
        ];
    }
}
