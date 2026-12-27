<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Models\AuditEntry;
use App\Models\SlaReview;
use App\Services\Audit\AuditLog;
use App\Services\Governance\QuarterlyReviews;
use App\Services\Register\AssetRegister;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The quarterly SLA review (spec section 39). */
class ReviewController extends GovernanceController
{
    public function __construct(private readonly QuarterlyReviews $reviews) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SlaReview::class);
        $now = CarbonImmutable::now($this->timezone());
        $lastEnded = $now->startOfQuarter();
        $suggest = $lastEnded->subQuarter();

        return view('governance.reviews.index', [
            'reviews' => SlaReview::query()->with(['generator:id,name', 'signer:id,name'])->orderByDesc('year')->orderByDesc('quarter')->orderByDesc('version')->paginate((int) config('assets.per_page')),
            'year' => (int) $suggest->year, 'quarter' => (int) $suggest->quarter, 'canGenerate' => $request->user()->can('generate', SlaReview::class), 'sections' => QuarterlyReviews::SECTIONS,
        ]);
    }

    public function show(Request $request, SlaReview $review): View
    {
        Gate::authorize('view', $review);
        $review->load(['generator:id,name', 'signer:id,name']);
        $user = $request->user();

        return view('governance.reviews.show', [
            'review' => $review, 'm' => $review->metrics, 'sections' => QuarterlyReviews::SECTIONS,
            'edit' => $review->status->value === 'draft' && $user->can('generate', SlaReview::class), 'sign' => $review->status->value === 'draft' && $user->can('signoff', SlaReview::class) && $review->generated_by !== $user->getKey(),
            'history' => AuditEntry::query()->where('subject_type', 'sla_review')->where('subject_id', $review->getKey())->with('actor:id,name')->orderBy('id')->get(), 'tz' => $this->timezone(),
            'other' => SlaReview::query()->where('year', $review->year)->where('quarter', $review->quarter)->whereKeyNot($review->getKey())->orderByDesc('version')->get(['id', 'reference', 'version', 'status']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('generate', SlaReview::class);
        $data = $request->validate(['year' => ['required', 'integer', 'between:2020,2100'], 'quarter' => ['required', 'integer', 'between:1,4']]);
        $review = null;
        $response = $this->run(function () use ($request, $data, &$review): void {
            $review = $this->reviews->generate($request->user(), (int) $data['year'], (int) $data['quarter']);
        }, 'Generated.');

        return $review === null ? $response : redirect()->route('reviews.show', $review)->with('status', "Generated as {$review->reference}. The figures are fixed; write what they mean.");
    }

    public function update(Request $request, SlaReview $review): RedirectResponse
    {
        Gate::authorize('generate', SlaReview::class);
        $data = $request->validate(['summary' => ['nullable', 'string', 'max:5000'], 'achievements' => ['nullable', 'string', 'max:5000'], 'concerns' => ['nullable', 'string', 'max:5000'], 'actions' => ['nullable', 'string', 'max:5000']]);

        return $this->run(fn () => $this->reviews->writeNarrative($review, $request->user(), $data), 'Saved.');
    }

    public function signoff(Request $request, SlaReview $review): RedirectResponse
    {
        Gate::authorize('signoff', SlaReview::class);

        return $this->run(fn () => $this->reviews->signOff($review, $request->user()), 'Signed off. It cannot change now.');
    }

    public function export(Request $request, SlaReview $review, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('view', $review);
        $audit->record('review.exported', ['subject' => $review, 'actor' => $request->user(), 'after' => ['reference' => $review->reference]]);
        $m = $review->metrics;

        $rows = [
            ['Review', $review->reference.' version '.$review->version], ['Quarter', $review->year.' Q'.$review->quarter], ['Period', $review->period_start->toDateString().' to '.$review->period_end->toDateString()], ['Status', $review->status->label()],
            ['Calls logged', (string) ($m['calls']['total'] ?? 0)], ['Calls measured against a target', (string) ($m['service']['measured'] ?? 0)],
            ['Response within target (%)', (string) ($m['service']['response_percent'] ?? 'no data')], ['Resolution within target (%)', (string) ($m['service']['resolution_percent'] ?? 'no data')],
            ['Breaches', (string) ($m['service']['breaches'] ?? 0)], ['Escalations', (string) ($m['calls']['escalations'] ?? 0)], ['Reopened', (string) ($m['calls']['reopened'] ?? 0)],
            ['Incidents declared', (string) ($m['incidents']['declared'] ?? 0)], ['Incidents resolved', (string) ($m['incidents']['resolved'] ?? 0)], ['Mean hours to resolve an incident', (string) ($m['incidents']['mean_hours_to_resolve'] ?? 'no data')],
            ['Problems opened', (string) ($m['problems']['opened'] ?? 0)], ['Problems resolved', (string) ($m['problems']['resolved'] ?? 0)], ['Known errors', (string) ($m['problems']['known_errors'] ?? 0)],
            ['Calls rated', (string) ($m['satisfaction']['rated'] ?? 0)], ['Average rating (1 to 5)', (string) ($m['satisfaction']['satisfaction_average'] ?? 'no data')], ['Availability (%)', 'not measured yet'],
        ];

        foreach (QuarterlyReviews::SECTIONS as $key => $label) {
            $rows[] = [$label, (string) ($review->narrative[$key] ?? '')];
        }

        foreach ($m['contracts'] ?? [] as $contract) {
            foreach ($contract['lines'] as $line) {
                $rows[] = [$contract['reference'].' '.$line['label'], 'target '.$line['target'].'%, attained '.($line['attained'] ?? 'no data').', credit R'.number_format($line['credit_cents'] / 100, 2, '.', '')];
            }
        }

        return response()->streamDownload(function () use ($rows, $register): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Measure', 'Value']);

            foreach ($rows as $row) {
                fputcsv($out, array_map([$register, 'guard'], $row));
            }

            fclose($out);
        }, strtolower($review->reference).'-v'.$review->version.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
