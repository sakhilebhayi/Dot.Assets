<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\ExceptionStatus;
use App\Enums\ReconClass;
use App\Enums\ResolutionKind;
use App\Enums\RunStatus;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Reconciliation\ExceptionWorkflow;
use App\Services\Reconciliation\ReconciliationRefused;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Support\CurrentOrganisation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

class RunLifecycleTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReconciliation();
        $this->asset('R-1', ['acquisition_date' => '2018-01-01']);
        $this->asset('R-2', ['acquisition_date' => '2018-01-01']);
        $this->financialRegister([['R-1', 10000, 8000, 'Asset R-1', '2018-01-01', '', 'CC1', 'no'], ['F-9', 100, 100, 'Finance only', '2018-01-01', '', 'CC1', 'no']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReconciliation();
        parent::tearDown();
    }

    private function inOrg(callable $do): mixed
    {
        return CurrentOrganisation::run($this->team->id, $do);
    }

    private function accept(ReconciliationException $case, string $why = 'Explained and accepted'): void
    {
        $this->inOrg(function () use ($case, $why): void {
            $flow = app(ExceptionWorkflow::class);
            $flow->propose($this->uploader, $case->refresh(), ResolutionKind::AcceptVariance, $why);
            $flow->decide($this->approver, $case->refresh(), true, 'Agreed');
        });
    }

    public function test_a_run_with_no_financial_register_is_refused_and_says_what_to_do(): void
    {
        DB::table('import_batches')->update(['status' => 'rolled_back']);

        $this->expectException(ReconciliationRefused::class);
        $this->expectExceptionMessage('Import one first');

        $this->inOrg(fn () => app(ReconciliationRuns::class)->start($this->uploader, []));
    }

    public function test_starting_the_same_run_while_one_is_waiting_returns_that_run(): void
    {
        Queue::fake();

        $first = $this->inOrg(fn () => app(ReconciliationRuns::class)->start($this->uploader, []));
        $second = $this->inOrg(fn () => app(ReconciliationRuns::class)->start($this->approver, []));

        $this->assertSame($first->id, $second->id, 'a double click or two people at once make one run');
        $this->assertSame(RunStatus::Queued, $first->status);
        $this->assertSame(1, ReconciliationRun::query()->forOrganisation($this->team->id)->count());
    }

    public function test_the_job_claims_a_run_once(): void
    {
        Queue::fake();
        $run = $this->inOrg(fn () => app(ReconciliationRuns::class)->start($this->uploader, []));

        $this->inOrg(fn () => app(ReconciliationRuns::class)->execute($run->id));
        $count = $this->inOrg(fn () => ReconciliationException::query()->where('run_id', $run->id)->count());
        $this->inOrg(fn () => app(ReconciliationRuns::class)->execute($run->id));

        $this->assertSame($count, $this->inOrg(fn () => ReconciliationException::query()->where('run_id', $run->id)->count()), 'a second delivery finds nothing to claim');
        $this->assertSame(RunStatus::Completed, $run->refresh()->status);
    }

    public function test_the_same_inputs_after_a_finished_run_need_an_explicit_run_again(): void
    {
        $this->reconcile();

        try {
            $this->reconcile();
            $this->fail('expected a refusal');
        } catch (ReconciliationRefused $e) {
            $this->assertStringContainsString('Run again', $e->getMessage());
        }

        $again = $this->reconcile([], true);
        $this->assertSame(2, $again->version);
    }

    public function test_a_new_version_replaces_the_open_cases_and_keeps_the_owner_and_due_date(): void
    {
        $first = $this->reconcile();
        $case = $this->caseOf($first, 'missing_in_register', 'F-9');
        $this->inOrg(fn () => app(ExceptionWorkflow::class)->assign($this->uploader, $case, $this->approver->id, now()->addDays(3)->toDateString()));

        $second = $this->reconcile([], true);

        $old = $this->inOrg(fn () => ReconciliationException::query()->whereKey($case->id)->firstOrFail());
        $new = $this->caseOf($second, 'missing_in_register', 'F-9');

        $this->assertSame(ExceptionStatus::Superseded, $old->status);
        $this->assertSame($this->approver->id, $new->owner_id);
        $this->assertSame(now()->addDays(3)->toDateString(), $new->due_on->toDateString());
        $this->assertGreaterThan($old->number, $new->number, 'a number is never reused');
    }

    public function test_a_signed_off_run_cannot_be_signed_off_by_its_starter_or_while_cases_are_open(): void
    {
        $run = $this->reconcile();

        try {
            $this->inOrg(fn () => app(ReconciliationRuns::class)->signOff($this->approver, $run));
            $this->fail('open cases');
        } catch (ReconciliationRefused $e) {
            $this->assertStringContainsString('still open', $e->getMessage());
        }

        $this->inOrg(function () use ($run): void {
            foreach (ReconciliationException::query()->where('run_id', $run->id)->get() as $case) {
                $this->accept($case);
            }
        });

        $this->expectException(ApprovalRefused::class);
        $this->inOrg(fn () => app(ReconciliationRuns::class)->signOff($this->uploader, $run->refresh()));
    }

    public function test_a_signed_off_run_is_frozen_in_the_service_and_in_the_database(): void
    {
        $run = $this->reconcile();
        $this->inOrg(function () use ($run): void {
            foreach (ReconciliationException::query()->where('run_id', $run->id)->get() as $case) {
                $this->accept($case);
            }

            app(ReconciliationRuns::class)->signOff($this->approver, $run->refresh(), 'Checked');
        });

        $this->assertSame(RunStatus::Approved, $run->refresh()->status);
        $case = $this->caseOf($run, 'missing_in_register');

        try {
            $this->inOrg(fn () => app(ExceptionWorkflow::class)->assign($this->uploader, $case, $this->uploader->id, null));
            $this->fail('the service must refuse');
        } catch (ReconciliationRefused $e) {
            $this->assertStringContainsString('signed off', $e->getMessage());
        }

        $this->expectException(QueryException::class);
        DB::table('reconciliation_exceptions')->where('id', $case->id)->update(['owner_id' => null, 'decision_note' => 'tampered']);
    }

    public function test_a_signed_off_run_cannot_have_a_case_deleted_either(): void
    {
        $run = $this->reconcile();
        $this->inOrg(function () use ($run): void {
            foreach (ReconciliationException::query()->where('run_id', $run->id)->get() as $case) {
                $this->accept($case);
            }

            app(ReconciliationRuns::class)->signOff($this->approver, $run->refresh());
        });

        $this->expectException(QueryException::class);
        DB::table('reconciliation_exceptions')->where('run_id', $run->id)->delete();
    }

    public function test_an_older_version_cannot_be_signed_off_once_a_newer_one_exists(): void
    {
        $first = $this->reconcile();
        $this->reconcile([], true);
        $this->inOrg(function () use ($first): void {
            foreach (ReconciliationException::query()->where('run_id', $first->id)->where('status', '!=', 'superseded')->get() as $case) {
                $this->accept($case);
            }
        });

        $this->expectException(ReconciliationRefused::class);
        $this->expectExceptionMessage('newer version');
        $this->inOrg(fn () => app(ReconciliationRuns::class)->signOff($this->approver, $first->refresh()));
    }

    public function test_a_failed_run_leaves_nothing_behind_and_can_be_started_again(): void
    {
        Queue::fake();
        $run = $this->inOrg(fn () => app(ReconciliationRuns::class)->start($this->uploader, []));
        $this->inOrg(fn () => app(ReconciliationRuns::class)->execute($run->id));
        $run->forceFill(['status' => RunStatus::Running])->save();

        $this->inOrg(fn () => app(ReconciliationRuns::class)->markFailed($run->id, 'The worker was stopped.'));

        $this->assertSame(RunStatus::Failed, $run->refresh()->status);
        $this->assertSame(0, $this->inOrg(fn () => ReconciliationException::query()->where('run_id', $run->id)->count()));
        $this->assertSame('The worker was stopped.', $run->message);
        $this->assertSame(RunStatus::Queued, $this->inOrg(fn () => app(ReconciliationRuns::class)->start($this->uploader, [])->status), 'a failed run does not block a new one');
    }

    public function test_every_step_is_in_the_audit_chain(): void
    {
        $run = $this->reconcile();
        $case = $this->caseOf($run, 'missing_in_register', 'F-9');
        $this->accept($case);

        $actions = DB::table('audit_entries')->where('organisation_id', $this->team->id)->where('action', 'like', 'reconciliation.%')->pluck('action')->all();

        foreach (['reconciliation.run.started', 'reconciliation.run.completed', 'reconciliation.exception.proposed', 'reconciliation.exception.approved'] as $expected) {
            $this->assertContains($expected, $actions);
        }

        $this->assertTrue($this->inOrg(fn () => app(AuditLog::class)->verify($this->team->id))['ok']);
        $this->assertSame(ReconClass::MissingInRegister, $case->class);
    }
}
