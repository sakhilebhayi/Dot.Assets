<?php

namespace Tests\Feature\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Enums\ExceptionStatus;
use App\Enums\ReconClass;
use App\Enums\ResolutionKind;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Disposal;
use App\Models\MatchLink;
use App\Models\ReconciliationException;
use App\Services\Access\ApprovalRefused;
use App\Services\Disposal\Disposals;
use App\Services\Reconciliation\ExceptionWorkflow;
use App\Services\Reconciliation\ReconciliationRefused;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

class ExceptionWorkflowTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReconciliation();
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

    private function flow(): ExceptionWorkflow
    {
        return app(ExceptionWorkflow::class);
    }

    private function propose(ReconciliationException $case, ResolutionKind $kind, string $why = 'Checked with the finance team'): ReconciliationException
    {
        return $this->in(fn () => $this->flow()->propose($this->uploader, $case->refresh(), $kind, $why));
    }

    private function approve(ReconciliationException $case, bool $yes = true, ?string $note = 'Agreed'): ReconciliationException
    {
        return $this->in(fn () => $this->flow()->decide($this->approver, $case->refresh(), $yes, $note));
    }

    public function test_one_person_proposes_and_a_different_person_decides(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->caseOf($this->reconcile(), 'missing_in_register');

        $proposed = $this->propose($case, ResolutionKind::FlagFinance);
        $this->assertSame(ExceptionStatus::Proposed, $proposed->status);

        try {
            $this->in(fn () => $this->flow()->decide($this->uploader, $proposed->refresh(), true, 'Self'));
            $this->fail('the proposer must not decide');
        } catch (ApprovalRefused $e) {
            $this->assertStringContainsString('your own', $e->getMessage());
        }

        $done = $this->approve($proposed);
        $this->assertSame(ExceptionStatus::Resolved, $done->status);
        $this->assertSame($this->approver->id, $done->decided_by);
        $this->assertFalse($done->register_changed);
    }

    public function test_a_person_without_the_right_cannot_propose_or_decide(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->caseOf($this->reconcile(), 'missing_in_register');
        $viewer = $this->member($this->team, Role::Auditor);

        $this->expectException(ApprovalRefused::class);
        $this->in(fn () => $this->flow()->propose($viewer, $case, ResolutionKind::AcceptVariance, 'Looks fine to me'));
    }

    public function test_turning_a_proposal_down_needs_a_reason_and_reopens_the_case(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->propose($this->caseOf($this->reconcile(), 'missing_in_register'), ResolutionKind::AcceptVariance);

        try {
            $this->approve($case, false, '');
            $this->fail('a reason is needed');
        } catch (ReconciliationRefused $e) {
            $this->assertStringContainsString('why', $e->getMessage());
        }

        $reopened = $this->approve($case, false, 'Not good enough, find the invoice');

        $this->assertSame(ExceptionStatus::Open, $reopened->status);
        $this->assertNull($reopened->resolution);
        $this->assertSame('Not good enough, find the invoice', $reopened->decision_note);
        $this->assertSame(ExceptionStatus::Proposed, $this->propose($reopened, ResolutionKind::FlagFinance, 'Raised with finance')->status, 'it can be proposed again');
    }

    public function test_an_answer_that_does_not_fit_the_kind_of_case_is_refused(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->caseOf($this->reconcile(), 'missing_in_register');

        $this->expectException(ReconciliationRefused::class);
        $this->propose($case, ResolutionKind::WriteOff);
    }

    public function test_updating_the_register_to_agree_with_finance_goes_through_the_register_writer(): void
    {
        $this->asset('W-1', ['acquisition_cost_cents' => 2000000, 'current_value_cents' => 800000]);
        $this->financialRegister([['W-1', 21000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no']]);
        $run = $this->reconcile();
        $case = $this->propose($this->caseOf($run, 'cost_difference'), ResolutionKind::UpdateRegister, 'The invoice says R21 000');

        $this->assertSame(['acquisition_cost_cents' => 2100000], $case->proposal['fields']);

        $done = $this->approve($case);
        $asset = $this->in(fn () => Asset::query()->where('asset_number', 'W-1')->firstOrFail());

        $this->assertSame(2100000, $asset->acquisition_cost_cents);
        $this->assertTrue($done->register_changed);
        $this->assertSame(1, DB::table('asset_changes')->where('asset_id', $asset->id)->where('field', 'acquisition_cost_cents')->where('source', 'reconciliation:'.$run->id)->count());
    }

    public function test_a_register_that_moved_since_the_difference_was_found_cannot_be_overwritten(): void
    {
        $this->asset('W-1', ['acquisition_cost_cents' => 2000000, 'current_value_cents' => 800000]);
        $this->financialRegister([['W-1', 21000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->propose($this->caseOf($this->reconcile(), 'cost_difference'), ResolutionKind::UpdateRegister);

        $this->in(fn () => Asset::query()->where('asset_number', 'W-1')->update(['acquisition_cost_cents' => 2050000]));

        $this->expectException(ReconciliationRefused::class);
        $this->expectExceptionMessage('changed since');
        $this->approve($case);
    }

    public function test_a_cost_centre_difference_updates_the_register_to_finances_cost_centre(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC2', 'no']]);
        $case = $this->propose($this->caseOf($this->reconcile(), 'cost_centre_difference'), ResolutionKind::UpdateRegister);

        $this->approve($case);

        $this->assertSame('CC2', $this->in(fn () => Asset::query()->where('asset_number', 'W-1')->firstOrFail()->costCentre->code));
    }

    public function test_writing_off_an_asset_that_cannot_be_found_retires_and_disposes_it(): void
    {
        $this->asset('W-1', ['status' => 'missing']);
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->propose($this->caseOf($this->reconcile(), 'missing_but_financially_active'), ResolutionKind::WriteOff, 'Reported stolen, case number 123');

        $this->assertSame(['retired', 'disposed'], $case->proposal['path']);

        $this->approve($case);

        $this->assertSame(AssetLifecycle::Disposed, $this->in(fn () => Asset::query()->where('asset_number', 'W-1')->firstOrFail()->lifecycle));

        // P5: the write-off is a completed disposal of the register too, and it points back at the case.
        $disposal = $this->in(fn () => Disposal::query()->where('exception_id', $case->id)->firstOrFail());
        $this->assertSame(DisposalMethod::WriteOff, $disposal->method);
        $this->assertTrue($disposal->write_off);
        $this->assertSame(DisposalStatus::Completed, $disposal->status);
        $this->assertSame($this->uploader->id, $disposal->requested_by);
        $this->assertSame($this->approver->id, $disposal->completed_by);
        $this->assertSame(-800000, $disposal->gain_loss_cents);
        $this->assertSame($case->id, $disposal->exception_id);
    }

    public function test_a_write_off_is_refused_while_the_asset_is_in_a_disposal_or_a_movement_that_has_not_finished(): void
    {
        $this->asset('W-1', ['status' => 'missing']);
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->caseOf($this->reconcile(), 'missing_but_financially_active');
        $asset = $this->in(fn () => Asset::query()->where('asset_number', 'W-1')->firstOrFail());
        $this->in(fn () => app(Disposals::class)->request($this->uploader, $asset, DisposalMethod::Scrap, 'Beyond repair', now()->toDateString()));

        $this->expectException(ReconciliationRefused::class);
        $this->expectExceptionMessage('not finished');
        $this->propose($case, ResolutionKind::WriteOff, 'It has not been seen since the move');
    }

    public function test_an_asset_the_register_lacks_can_be_registered_from_the_financial_line(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-77', 5000, 4000, 'Projector', '2024-06-01', '2100100', 'CC1', 'no']]);
        $case = $this->propose($this->caseOf($this->reconcile(), 'missing_in_register', 'F-77'), ResolutionKind::NewAsset, 'It is in the boardroom');

        $this->approve($case);
        $asset = $this->in(fn () => Asset::query()->where('asset_number', 'F-77')->firstOrFail());

        $this->assertSame('Projector', $asset->description);
        $this->assertSame(500000, $asset->acquisition_cost_cents);
        $this->assertSame(400000, $asset->current_value_cents);
        $this->assertFalse($asset->pending_approval, 'the second person\'s decision stands as the approval');
    }

    public function test_confirming_a_possible_match_links_the_two_for_every_later_run(): void
    {
        $this->asset('A-011', ['description' => 'Dell Latitude laptop 14 inch', 'acquisition_cost_cents' => 1500000, 'current_value_cents' => 1200000, 'acquisition_date' => '2025-03-01']);
        $this->financialRegister([['LAP-0011', 15000, 12000, 'Dell Latitude laptop 14 inch', '2025-03-01', '', 'CC1', 'no']]);
        $first = $this->reconcile();
        $case = $this->propose($this->caseOf($first, 'possible_match'), ResolutionKind::LinkMatch, 'Same laptop, the finance system has its own tag');

        $this->approve($case);
        $this->assertSame(1, $this->in(fn () => MatchLink::query()->count()));

        $second = $this->reconcile([], true);

        $this->assertSame([], $this->classes($second), 'matched by the confirmed link now, with nothing left to say');
        $this->assertSame(1, $second->summary['by_layer']['link']);
    }

    public function test_the_owner_must_be_someone_who_can_work_on_cases_and_the_due_date_cannot_be_past(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->caseOf($this->reconcile(), 'missing_in_register');
        $reader = $this->member($this->team, Role::ReadOnly);

        try {
            $this->in(fn () => $this->flow()->assign($this->uploader, $case, $reader->id, null));
            $this->fail('a reader cannot be given a case');
        } catch (ReconciliationRefused $e) {
            $this->assertStringContainsString('cannot work', $e->getMessage());
        }

        $this->expectException(ReconciliationRefused::class);
        $this->in(fn () => $this->flow()->assign($this->uploader, $case, $this->approver->id, now()->subDay()->toDateString()));
    }

    public function test_bulk_steps_check_every_case_on_its_own(): void
    {
        $this->asset('W-1');
        $this->financialRegister([
            ['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'],
            ['F-1', 100, 100, 'Finance only one', '2024-06-01', '', 'CC1', 'no'],
            ['F-2', 100, 100, 'Finance only two', '2024-06-01', '', 'CC1', 'no'],
        ]);
        $run = $this->reconcile();
        $ids = $this->in(fn () => ReconciliationException::query()->where('run_id', $run->id)->pluck('id')->all());
        $flow = $this->flow();

        $result = $this->in(fn () => $flow->bulk($ids, fn (ReconciliationException $e) => $flow->propose($this->uploader, $e, ResolutionKind::WriteOff, 'Not a way to close this')));
        $this->assertSame(0, $result['done']);
        $this->assertCount(2, $result['failed']);

        $result = $this->in(fn () => $flow->bulk($ids, fn (ReconciliationException $e) => $flow->propose($this->uploader, $e, ResolutionKind::AcceptVariance, 'Known timing difference')));
        $this->assertSame(2, $result['done']);

        $result = $this->in(fn () => $flow->bulk($ids, fn (ReconciliationException $e) => $flow->decide($this->approver, $e, true, 'Agreed')));
        $this->assertSame(2, $result['done']);
        $this->assertSame(2, $this->in(fn () => ReconciliationException::query()->where('run_id', $run->id)->where('status', 'resolved')->count()));
    }

    public function test_case_numbers_are_sequential_and_never_shared_between_companies(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no'], ['F-2', 100, 100, 'Another', '2024-06-01', '', 'CC1', 'no']]);
        $run = $this->reconcile();

        $numbers = $this->in(fn () => ReconciliationException::query()->where('run_id', $run->id)->orderBy('number')->pluck('number')->all());

        $this->assertSame([1, 2], $numbers);
        $this->assertSame('EX-000001', $this->in(fn () => ReconciliationException::query()->where('number', 1)->firstOrFail()->reference()));
        $this->assertSame(ReconClass::MissingInRegister, $this->caseOf($run, 'missing_in_register', 'F-1')->class);
    }
}
