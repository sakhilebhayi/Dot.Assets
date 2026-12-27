<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reconciliation;

use App\Enums\ExceptionStatus;
use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\ReconClass;
use App\Enums\ResolutionKind;
use App\Enums\RunStatus;
use App\Http\Controllers\Controller;
use App\Models\CostCentre;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\ReconciliationRun;
use App\Models\RollForwardLine;
use App\Models\VerificationProject;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Reconciliation\ReconciliationRefused;
use App\Services\Reconciliation\ReconciliationReport;
use App\Services\Reconciliation\ReconciliationRules;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Services\Register\AssetRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RunController extends Controller
{
    public function __construct(private readonly ReconciliationRuns $runs, private readonly ReconciliationReport $report, private readonly ReconciliationRules $rules) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ReconciliationRun::class);

        $runs = ReconciliationRun::query()->with('starter:id,name')->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();
        $open = [];

        foreach ($runs as $run) {
            $counts = $run->isFinished() ? $this->report->counts($run) : null;
            $open[$run->getKey()] = $counts !== null ? $counts['by_status']['open'] + $counts['by_status']['proposed'] : null;
        }

        return view('reconciliation.index', [
            'runs' => $runs, 'open' => $open, 'canStart' => $request->user()->can('start', ReconciliationRun::class), 'canConfigure' => $request->user()->can('configure', ReconciliationRun::class),
            'options' => $this->options(), 'rules' => $this->rules->current(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('start', ReconciliationRun::class);

        $data = $request->validate([
            'financial_batch_id' => ['nullable', 'integer'], 'ledger_batch_id' => ['nullable', 'integer'], 'statement_batch_id' => ['nullable', 'integer'], 'verification_project_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'], 'cost_centre_id' => ['nullable', 'integer'], 'period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date'], 'again' => ['nullable', 'boolean'],
        ]);

        try {
            $run = $this->runs->start($request->user(), $data, (bool) ($data['again'] ?? false));
        } catch (ReconciliationRefused $e) {
            return back()->withInput()->withErrors(['run' => $e->getMessage()]);
        }

        return redirect()->route('reconciliation.runs.show', $run);
    }

    public function show(Request $request, ReconciliationRun $run): View
    {
        Gate::authorize('view', $run);

        $tab = in_array($request->query('tab'), ['cases', 'rollforward', 'additions'], true) ? (string) $request->query('tab') : 'cases';
        $filters = $request->only(['class', 'status', 'owner', 'overdue', 'q']);
        $user = $request->user();
        $newer = ReconciliationRun::query()->where('series_key', $run->series_key)->where('version', '>', $run->version)->where('status', '!=', RunStatus::Failed->value)->orderByDesc('version')->first();

        return view('reconciliation.show', [
            'run' => $run->load(['starter:id,name', 'financialBatch:id,original_name,options', 'verificationProject:id,name']), 'tab' => $tab, 'filters' => $filters, 'newer' => $newer,
            'counts' => $run->isFinished() ? $this->report->counts($run) : null, 'aging' => $run->isFinished() ? $this->report->aging($run) : [],
            'cases' => $tab === 'cases' && $run->isFinished() ? $this->report->exceptions($run, $filters)->with('owner:id,name')->paginate((int) config('assets.per_page'))->withQueryString() : null,
            'rollForward' => $tab === 'rollforward' ? RollForwardLine::query()->where('run_id', $run->getKey())->orderBy('source')->orderBy('gl_account')->orderBy('asset_class')->get() : collect(),
            'progress' => ['busy' => ! $run->isFinished() && $run->status !== RunStatus::Failed, 'phase' => $run->phase, 'done' => $run->progress_done],
            'classes' => ReconClass::cases(), 'statuses' => ExceptionStatus::cases(), 'workers' => $this->report->workers(), 'resolutions' => ResolutionKind::cases(),
            'can' => [
                'work' => $user->can('work', ReconciliationRun::class), 'decide' => $user->can('decide', ReconciliationRun::class), 'signoff' => $user->can('signoff', $run),
                'start' => $user->can('start', ReconciliationRun::class), 'export' => $user->can('export', $run),
            ],
        ]);
    }

    public function status(ReconciliationRun $run): JsonResponse
    {
        Gate::authorize('view', $run);

        return response()->json(['status' => $run->status->value, 'label' => $run->status->label(), 'phase' => $run->phase, 'done' => $run->progress_done, 'total' => $run->progress_total, 'message' => $run->message]);
    }

    public function signoff(Request $request, ReconciliationRun $run): RedirectResponse
    {
        Gate::authorize('signoff', $run);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->runs->signOff($request->user(), $run, $data['note'] ?? null);
        } catch (ReconciliationRefused|ApprovalRefused $e) {
            return back()->withErrors(['signoff' => $e->getMessage()]);
        }

        return redirect()->route('reconciliation.runs.show', $run)->with('status', 'The run is signed off. Nothing in it can change now.');
    }

    public function export(Request $request, ReconciliationRun $run, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', $run);

        $part = $request->query('part') === 'rollforward' ? 'rollforward' : 'cases';
        $audit->record('reconciliation.exported', ['subject' => $run, 'after' => ['part' => $part]]);

        return response()->streamDownload(function () use ($run, $part, $register): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $part === 'cases' ? $this->report->exceptionsHeader() : $this->report->rollForwardHeader());

            foreach ($part === 'cases' ? $this->report->exceptionLines($run) : $this->report->rollForwardLines($run) as $line) {
                fputcsv($out, array_map(fn ($cell) => $register->guard((string) $cell), $line));
            }

            fclose($out);
        }, 'reconciliation-run-'.$run->getKey().'-'.$part.'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        $batches = fn (ImportKind $kind) => ImportBatch::query()->where('kind', $kind->value)->where('status', ImportStatus::Applied->value)->orderByDesc('applied_at')->orderByDesc('id')->limit(30)->get()
            ->mapWithKeys(fn (ImportBatch $b) => [$b->getKey() => $b->original_name.' (to '.($b->option('as_at') ?? '?').')'])->all();

        return [
            'financial' => $batches(ImportKind::FinancialRegister), 'ledger' => $batches(ImportKind::GeneralLedger), 'statement' => $batches(ImportKind::AnnualFinancialStatement),
            'projects' => VerificationProject::query()->orderByDesc('id')->limit(50)->pluck('name', 'id')->all(),
            'departments' => Department::query()->whereNull('archived_at')->orderBy('name')->pluck('name', 'id')->all(),
            'costCentres' => CostCentre::query()->whereNull('archived_at')->orderBy('code')->get()->mapWithKeys(fn (CostCentre $c) => [$c->id => $c->code.' '.$c->name])->all(),
        ];
    }
}
