<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\ExceptionStatus;
use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Enums\RunStatus;
use App\Jobs\RunReconciliation;
use App\Models\CostCentre;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Models\VerificationProject;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Starting, running, finishing and signing off a reconciliation (spec sections 10 to 13).
 *
 * A run takes a copy of the rules and names the snapshots it was made from, so it can always be explained. Runs over the same period and scope are versions
 * of one series: starting the same inputs again while one is waiting or running returns that one; starting them again after one finished needs an explicit
 * "run again", and makes the next version, which replaces the open cases of the one before (their owners and due dates carry over). A signed-off run is
 * never touched again.
 */
class ReconciliationRuns
{
    public function __construct(
        private readonly ReconciliationRules $rules,
        private readonly Reconciler $reconciler,
        private readonly AuditLog $audit,
        private readonly ApprovalGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $input  financial_batch_id (default: the latest applied), ledger_batch_id, statement_batch_id, verification_project_id, department_id, cost_centre_id, period_start, period_end
     *
     * @throws ReconciliationRefused
     */
    public function start(User $actor, array $input, bool $again = false): ReconciliationRun
    {
        $organisation = (int) CurrentOrganisation::id();

        $financial = $this->batch($input['financial_batch_id'] ?? null, ImportKind::FinancialRegister) ?? $this->latest(ImportKind::FinancialRegister);

        if ($financial === null) {
            throw new ReconciliationRefused('There is no financial register to reconcile against. Import one first (Imports, then Financial register) and have it approved.');
        }

        $ledger = $this->batch($input['ledger_batch_id'] ?? null, ImportKind::GeneralLedger);
        $statement = $this->batch($input['statement_batch_id'] ?? null, ImportKind::AnnualFinancialStatement);
        $project = $this->project($input['verification_project_id'] ?? null);
        $department = $this->structure(Department::class, $input['department_id'] ?? null, 'department');
        $costCentre = $this->structure(CostCentre::class, $input['cost_centre_id'] ?? null, 'cost centre');

        $end = $this->date($input['period_end'] ?? null) ?? (string) $financial->option('as_at');
        $start = $this->date($input['period_start'] ?? null) ?? ($ledger?->option('period_start') ?: Carbon::parse($end)->subYear()->addDay()->toDateString());

        if ($start > $end) {
            throw new ReconciliationRefused('The period cannot start after it ends.');
        }

        [$run, $new] = DB::transaction(function () use ($actor, $organisation, $financial, $ledger, $statement, $project, $department, $costCentre, $start, $end, $again): array {
            $rules = $this->rules->current();
            $inputs = [
                'financial' => $financial->getKey(), 'ledger' => $ledger?->getKey(), 'statement' => $statement?->getKey(), 'project' => $project?->getKey(), 'department' => $department?->getKey(),
                'cost_centre' => $costCentre?->getKey(), 'period' => [$start, $end], 'rules' => $rules,
            ];
            $hash = hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR));
            $series = hash('sha256', $organisation.'|'.$end.'|'.($department?->getKey() ?? 0).'|'.($costCentre?->getKey() ?? 0));

            $same = ReconciliationRun::query()->where('series_key', $series)->where('inputs_hash', $hash)->orderByDesc('version')->first();

            if ($same !== null && in_array($same->status, [RunStatus::Queued, RunStatus::Running], true)) {
                return [$same, false];
            }

            if ($same !== null && $same->isFinished() && ! $again) {
                throw new ReconciliationRefused("Nothing has changed since version {$same->version} of this run (same files, same rules). Open it, or choose \"Run again\" to make a new version.");
            }

            return [$this->create($actor, $series, $hash, [
                'period_start' => $start, 'period_end' => $end, 'financial_batch_id' => $financial->getKey(), 'ledger_batch_id' => $ledger?->getKey(), 'statement_batch_id' => $statement?->getKey(),
                'verification_project_id' => $project?->getKey(), 'department_id' => $department?->getKey(), 'cost_centre_id' => $costCentre?->getKey(), 'rules' => $rules,
            ]), true];
        });

        if (! $new) {
            return $run;
        }

        RunReconciliation::dispatch($run->getKey(), $organisation);

        return $run->refresh();
    }

    /**
     * Do the work of a queued run. Safe to call twice: only one caller claims it.
     */
    public function execute(int $runId): void
    {
        $claimed = ReconciliationRun::query()->whereKey($runId)->where('status', RunStatus::Queued->value)
            ->update(['status' => RunStatus::Running->value, 'started_at' => now(), 'phase' => 'Starting', 'updated_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $run = ReconciliationRun::query()->findOrFail($runId);

        try {
            $sink = new ExceptionSink($run, (int) ($run->rules['due_days'] ?? 30));
            $summary = $this->reconciler->execute($run, $sink, function (string $phase, int $done, int $total) use ($run): void {
                ReconciliationRun::query()->whereKey($run->getKey())->update(['phase' => mb_substr($phase, 0, 40), 'progress_done' => $done, 'progress_total' => $total, 'updated_at' => now()]);
            });

            DB::transaction(function () use ($run, $summary): void {
                $this->carryOver($run);
                $run->forceFill(['status' => RunStatus::Completed, 'phase' => null, 'summary' => $summary, 'completed_at' => now(), 'message' => null])->save();
                $this->audit->record('reconciliation.run.completed', [
                    'subject' => $run, 'actor' => $run->started_by, 'source' => 'reconciliation', 'reason' => $run->label().' found '.$summary['exceptions'].' difference(s)',
                    'after' => ['exceptions' => $summary['exceptions'], 'matched' => $summary['matched'], 'classes' => $summary['classes']],
                ]);
            });
        } catch (Throwable $e) {
            report($e);
            $this->markFailed($runId, 'The run failed: '.mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** Take away what a failed run wrote and say it failed. A signed-off run is never touched. */
    public function markFailed(int $runId, string $message): void
    {
        DB::transaction(function () use ($runId, $message): void {
            $run = ReconciliationRun::query()->find($runId);

            if ($run === null || $run->isSignedOff() || $run->status === RunStatus::Completed) {
                return;
            }

            DB::table('reconciliation_exceptions')->where('run_id', $run->getKey())->delete();
            DB::table('reconciliation_rollforward')->where('run_id', $run->getKey())->delete();
            $run->forceFill(['status' => RunStatus::Failed, 'phase' => null, 'message' => mb_substr($message, 0, 500), 'completed_at' => now()])->save();
            $this->audit->record('reconciliation.run.failed', ['subject' => $run, 'actor' => $run->started_by, 'source' => 'reconciliation', 'reason' => $message]);
        });
    }

    /**
     * @throws ReconciliationRefused
     * @throws ApprovalRefused
     */
    public function signOff(User $reviewer, ReconciliationRun $run, ?string $note = null): ReconciliationRun
    {
        return DB::transaction(function () use ($reviewer, $run, $note): ReconciliationRun {
            $run = ReconciliationRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->isSignedOff()) {
                throw new ReconciliationRefused('This run is already signed off.');
            }

            if ($run->status !== RunStatus::Completed) {
                throw new ReconciliationRefused('Only a run that has finished can be signed off.');
            }

            $this->guard->assertDifferentPeople($run->started_by, $reviewer->getKey(), 'reconciliation run');

            $newer = ReconciliationRun::query()->where('series_key', $run->series_key)->where('version', '>', $run->version)->where('status', '!=', RunStatus::Failed->value)->exists();

            if ($newer) {
                throw new ReconciliationRefused('A newer version of this run exists. Sign that one off instead.');
            }

            $active = ReconciliationException::query()->where('run_id', $run->getKey())->whereIn('status', [ExceptionStatus::Open->value, ExceptionStatus::Proposed->value])->count();

            if ($active > 0) {
                throw new ReconciliationRefused($active === 1 ? 'One case is still open. Resolve it first.' : "{$active} cases are still open or waiting for a decision. Resolve them first.");
            }

            $run->forceFill(['status' => RunStatus::Approved, 'approved_by' => $reviewer->getKey(), 'approved_at' => now(), 'approval_note' => $note !== null ? mb_substr($note, 0, 500) : null])->save();

            $this->audit->record('reconciliation.run.signed_off', [
                'subject' => $run, 'actor' => $reviewer, 'reason' => $note, 'approval_status' => 'approved', 'before' => ['status' => RunStatus::Completed->value],
                'after' => ['status' => RunStatus::Approved->value, 'version' => $run->version, 'exceptions' => $run->summary['exceptions'] ?? null],
            ]);

            return $run;
        });
    }

    /** @param  array<string, mixed>  $values */
    private function create(User $actor, string $series, string $hash, array $values): ReconciliationRun
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($actor, $series, $hash, $values): ReconciliationRun {
                    $version = (int) ReconciliationRun::query()->where('series_key', $series)->max('version') + 1;

                    $run = ReconciliationRun::query()->create($values + [
                        'series_key' => $series, 'version' => $version, 'status' => RunStatus::Queued, 'inputs_hash' => $hash, 'started_by' => $actor->getKey(),
                    ]);

                    $this->audit->record('reconciliation.run.started', [
                        'subject' => $run, 'actor' => $actor, 'reason' => $run->label().' for the period ending '.$run->period_end->toDateString(),
                        'after' => ['version' => $version, 'financial_batch' => $run->financial_batch_id, 'ledger_batch' => $run->ledger_batch_id, 'statement_batch' => $run->statement_batch_id, 'verification_project' => $run->verification_project_id],
                    ]);

                    return $run;
                });
            } catch (UniqueConstraintViolationException) {
                // Two people started a version at the same moment: the second takes the next number.
                continue;
            }
        }

        throw new ReconciliationRefused('Another run was started at the same moment. Try again.');
    }

    /** The newer version replaces the cases the older ones left open; the owner and due date someone gave a case carry over to the same case. */
    private function carryOver(ReconciliationRun $run): void
    {
        $older = ReconciliationRun::query()->where('series_key', $run->series_key)->where('version', '<', $run->version)->where('status', '!=', RunStatus::Approved->value)->pluck('id')->all();

        if ($older === []) {
            return;
        }

        $active = [ExceptionStatus::Open->value, ExceptionStatus::Proposed->value];

        foreach (ReconciliationException::query()->whereIn('run_id', $older)->whereIn('status', $active)->where(fn ($q) => $q->whereNotNull('owner_id')->orWhereNotNull('due_on'))->orderBy('id')->toBase()->lazyById(500) as $previous) {
            $update = array_filter(['owner_id' => $previous->owner_id], fn ($v) => $v !== null);

            // A due date someone moved is kept; the default one is not (the new run has its own).
            if ($previous->owner_id !== null || $previous->due_on !== null) {
                DB::table('reconciliation_exceptions')->where('run_id', $run->getKey())->where('class', $previous->class)->where('asset_number', $previous->asset_number)
                    ->update($update + ['due_on' => $previous->due_on]);
            }
        }

        ReconciliationException::query()->whereIn('run_id', $older)->whereIn('status', $active)->update(['status' => ExceptionStatus::Superseded->value, 'updated_at' => now()]);
    }

    private function batch(mixed $id, ImportKind $kind): ?ImportBatch
    {
        if ($id === null || $id === '') {
            return null;
        }

        $batch = ImportBatch::query()->whereKey((int) $id)->where('kind', $kind->value)->where('status', ImportStatus::Applied->value)->first();

        if ($batch === null) {
            throw new ReconciliationRefused('That '.mb_strtolower($kind->label()).' is not available: only an approved, applied import can be used.');
        }

        return $batch;
    }

    private function latest(ImportKind $kind): ?ImportBatch
    {
        return ImportBatch::query()->where('kind', $kind->value)->where('status', ImportStatus::Applied->value)->orderByDesc('applied_at')->orderByDesc('id')->first();
    }

    private function project(mixed $id): ?VerificationProject
    {
        if ($id === null || $id === '') {
            return null;
        }

        return VerificationProject::query()->find((int) $id) ?? throw new ReconciliationRefused('That verification project does not exist.');
    }

    /**
     * @param  class-string<Department|CostCentre>  $class
     */
    private function structure(string $class, mixed $id, string $what): Department|CostCentre|null
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $class::query()->find((int) $id) ?? throw new ReconciliationRefused("That {$what} does not exist.");
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
            throw new ReconciliationRefused('One of the dates is not a date.');
        }
    }
}
