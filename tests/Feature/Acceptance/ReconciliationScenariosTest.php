<?php

namespace Tests\Feature\Acceptance;

use App\Enums\ExceptionStatus;
use App\Enums\ResolutionKind;
use App\Enums\RunStatus;
use App\Models\Asset;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Reconciliation\ExceptionWorkflow;
use App\Services\Reconciliation\ReconciliationRefused;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/** UAT scenarios 6 to 9 (reconcile, identify exception, resolve exception, approve reconciliation): docs/uat/ACCEPTANCE.md. */
class ReconciliationScenariosTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReconciliation();
        // The physical register has R-1 (cost R20 000), R-2 and R-3; finance has R-1 at R21 000, R-2 and F-9 (which nobody has).
        $this->asset('R-1', ['acquisition_cost_cents' => 2000000, 'current_value_cents' => 800000, 'acquisition_date' => '2018-01-01']);
        $this->asset('R-2', ['acquisition_date' => '2018-01-01']);
        $this->asset('R-3', ['acquisition_date' => '2018-01-01']);
        $this->financialRegister([
            ['R-1', 21000, 8000, 'Asset R-1', '2018-01-01', '', 'CC1', 'no'],
            ['R-2', 10000, 8000, 'Asset R-2', '2018-01-01', '', 'CC1', 'no'],
            ['F-9', 100, 100, 'Finance only', '2018-01-01', '', 'CC1', 'no'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReconciliation();
        parent::tearDown();
    }

    private function in(callable $do): mixed
    {
        return CurrentOrganisation::run($this->team->id, $do);
    }

    public function test_scenario_06_reconcile_asset(): void
    {
        // Acceptance: a run compares the physical register with the financial register, counts what matched, and keeps the run, its rules and its
        // numbers as a record that cannot be altered afterwards.
        $run = $this->reconcile();

        $this->assertSame(RunStatus::Completed, $run->status);
        $this->assertGreaterThan(0, $this->in(fn () => ReconciliationException::query()->where('run_id', $run->id)->count()));
        $this->assertSame(1, $this->in(fn () => ReconciliationRun::query()->count()));
    }

    public function test_scenario_07_identify_exception(): void
    {
        // Acceptance: each difference becomes ONE numbered case of a named class: R-1's cost differs, R-3 is not in finance's register, F-9 is not in ours;
        // R-2 agrees and makes no case.
        $classes = $this->classes($this->reconcile());

        $this->assertSame(1, $classes['cost_difference'] ?? 0);
        $this->assertSame(1, $classes['missing_in_register'] ?? 0, 'F-9 is in finance but not in the register');
        $this->assertSame(1, $classes['missing_in_finance'] ?? 0, 'R-3 is in the register but not in finance');
        $this->assertSame(0, $this->in(fn () => ReconciliationException::query()->where('asset_number', 'R-2')->count()));
    }

    public function test_scenario_08_resolve_exception(): void
    {
        // Acceptance: the cost difference is resolved by PROPOSING "update the register to finance's figure" with a reason; a SECOND person decides; only then
        // does the register change, through its one writer, with a full trail. Nobody approves their own proposal.
        $run = $this->reconcile();
        $case = $this->caseOf($run, 'cost_difference');
        $flow = app(ExceptionWorkflow::class);

        $proposed = $this->in(fn () => $flow->propose($this->uploader, $case->refresh(), ResolutionKind::UpdateRegister, 'The invoice says R21 000'));
        $this->assertSame(ExceptionStatus::Proposed, $proposed->status);
        $this->assertSame(2000000, $this->in(fn () => Asset::query()->where('asset_number', 'R-1')->value('acquisition_cost_cents')), 'nothing changes on a proposal');

        try {
            $this->in(fn () => $flow->decide($this->uploader, $proposed->refresh(), true, 'Self'));
            $this->fail('the proposer cannot decide');
        } catch (ApprovalRefused) {
            $this->assertSame(2000000, $this->in(fn () => Asset::query()->where('asset_number', 'R-1')->value('acquisition_cost_cents')));
        }

        $done = $this->in(fn () => $flow->decide($this->approver, $proposed->refresh(), true, 'Agreed'));
        $this->assertTrue($done->register_changed);
        $this->assertSame(2100000, $this->in(fn () => Asset::query()->where('asset_number', 'R-1')->value('acquisition_cost_cents')));
    }

    public function test_scenario_09_approve_reconciliation(): void
    {
        // Acceptance: a run is approved only when EVERY case is decided, by someone who did not start it; once approved it is frozen in the service and in
        // the database, and the audit trail is intact.
        $run = $this->reconcile();
        $runs = app(ReconciliationRuns::class);

        try {
            $this->in(fn () => $runs->signOff($this->approver, $run));
            $this->fail('cases are open');
        } catch (ReconciliationRefused $e) {
            $this->assertStringContainsString('still open', $e->getMessage());
        }

        $this->in(function () use ($run): void {
            $flow = app(ExceptionWorkflow::class);

            foreach (ReconciliationException::query()->where('run_id', $run->id)->get() as $case) {
                $flow->propose($this->uploader, $case->refresh(), ResolutionKind::AcceptVariance, 'Explained and accepted');
                $flow->decide($this->approver, $case->refresh(), true, 'Agreed');
            }
        });

        try {
            $this->in(fn () => $runs->signOff($this->uploader, $run->refresh()));
            $this->fail('the person who started the run cannot approve it');
        } catch (ApprovalRefused) {
            $this->assertNotSame(RunStatus::Approved, $run->refresh()->status);
        }

        $this->in(fn () => $runs->signOff($this->approver, $run->refresh(), 'Checked'));
        $this->assertSame(RunStatus::Approved, $run->refresh()->status);
        $this->assertTrue($this->in(fn () => app(AuditLog::class)->verify($this->team->id)['ok']));
    }
}
