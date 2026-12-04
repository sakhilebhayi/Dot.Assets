<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reconciliation;

use App\Enums\ResolutionKind;
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Services\Access\ApprovalRefused;
use App\Services\Reconciliation\ExceptionWorkflow;
use App\Services\Reconciliation\ReconciliationRefused;
use App\Services\Reconciliation\ReconciliationReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExceptionController extends Controller
{
    public function __construct(private readonly ExceptionWorkflow $workflow, private readonly ReconciliationReport $report) {}

    public function show(Request $request, ReconciliationException $exception): View
    {
        Gate::authorize('view', $exception);

        $user = $request->user();
        $exception->load(['run', 'asset:id,asset_number,description', 'owner:id,name', 'proposer:id,name', 'decider:id,name']);
        $history = AuditEntry::query()->where('subject_type', 'reconciliation_exception')->where('subject_id', $exception->getKey())->with('actor:id,name')->orderBy('id')->get();
        $editable = ! $exception->run->isSignedOff() && $exception->status->isActive();

        return view('reconciliation.exception', [
            'exception' => $exception, 'history' => $history, 'workers' => $this->report->workers(), 'resolutions' => $exception->class->resolutions(),
            'canWork' => $editable && $user->can('work', $exception), 'canDecide' => $editable && $user->can('decide', $exception) && $exception->proposed_by !== $user->getKey(),
            'isProposer' => $exception->proposed_by === $user->getKey(),
        ]);
    }

    public function assign(Request $request, ReconciliationException $exception): RedirectResponse
    {
        Gate::authorize('work', $exception);
        $data = $request->validate(['owner_id' => ['nullable', 'integer'], 'due_on' => ['nullable', 'date']]);

        try {
            $this->workflow->assign($request->user(), $exception, isset($data['owner_id']) ? (int) $data['owner_id'] : null, $data['due_on'] ?? null);
        } catch (ReconciliationRefused|ApprovalRefused $e) {
            return back()->withErrors(['case' => $e->getMessage()]);
        }

        return back()->with('status', 'Saved.');
    }

    public function propose(Request $request, ReconciliationException $exception): RedirectResponse
    {
        Gate::authorize('work', $exception);
        $data = $request->validate(['resolution' => ['required', Rule::enum(ResolutionKind::class)], 'reason' => ['required', 'string', 'max:500']]);

        try {
            $this->workflow->propose($request->user(), $exception, ResolutionKind::from($data['resolution']), $data['reason']);
        } catch (ReconciliationRefused|ApprovalRefused $e) {
            return back()->withInput()->withErrors(['case' => $e->getMessage()]);
        }

        return back()->with('status', 'Proposed. Someone else has to decide it.');
    }

    public function decide(Request $request, ReconciliationException $exception): RedirectResponse
    {
        Gate::authorize('decide', $exception);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->workflow->decide($request->user(), $exception, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (ReconciliationRefused|ApprovalRefused $e) {
            return back()->withErrors(['case' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'approve' ? 'Approved and carried out.' : 'Turned down. The case is open again.');
    }

    /** One action for the cases ticked on a run's list: give them to someone, propose one answer for them, or decide the proposals waiting. */
    public function bulk(Request $request, ReconciliationRun $run): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:assign,propose,approve,reject'], 'ids' => ['required', 'array', 'min:1', 'max:'.ExceptionWorkflow::MAX_BULK], 'ids.*' => ['integer'],
            'owner_id' => ['nullable', 'integer'], 'due_on' => ['nullable', 'date'], 'resolution' => ['nullable', Rule::enum(ResolutionKind::class)], 'reason' => ['nullable', 'string', 'max:500'], 'note' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        Gate::authorize(in_array($data['action'], ['approve', 'reject'], true) ? 'decide' : 'work', ReconciliationException::class);

        $ids = array_map('intval', $data['ids']);
        // Only this run's cases, whatever ids the form sent.
        $ids = ReconciliationException::query()->where('run_id', $run->getKey())->whereIn('id', $ids)->pluck('id')->all();

        $result = $this->workflow->bulk($ids, function (ReconciliationException $e) use ($data, $user): void {
            match ($data['action']) {
                'assign' => $this->workflow->assign($user, $e, isset($data['owner_id']) ? (int) $data['owner_id'] : null, $data['due_on'] ?? null),
                'propose' => $this->workflow->propose($user, $e, ResolutionKind::from((string) ($data['resolution'] ?? '')), (string) ($data['reason'] ?? '')),
                'approve' => $this->workflow->decide($user, $e, true, $data['note'] ?? null),
                'reject' => $this->workflow->decide($user, $e, false, $data['note'] ?? null),
                default => throw new ReconciliationRefused('That is not something that can be done to many cases at once.'),
            };
        });

        $back = redirect()->route('reconciliation.runs.show', $run)->with('status', $result['done'].' case'.($result['done'] === 1 ? '' : 's').' done.');

        return $result['failed'] === [] ? $back : $back->with('bulk_failed', $result['failed']);
    }
}
