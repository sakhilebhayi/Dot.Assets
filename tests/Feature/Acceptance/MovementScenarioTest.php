<?php

namespace Tests\Feature\Acceptance;

use App\Enums\MovementStatus;
use App\Models\Movement;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Movement\Movements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

/** UAT scenario 5 (move asset): docs/uat/ACCEPTANCE.md. */
class MovementScenarioTest extends TestCase
{
    use BuildsLife;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLife();
    }

    protected function tearDown(): void
    {
        $this->tearDownLife();
        parent::tearDown();
    }

    public function test_scenario_05_move_asset(): void
    {
        $asset = $this->inService();
        $svc = app(Movements::class);
        $to = ['location_id' => $this->other['location']->id, 'custodian_id' => $this->other['custodian']->id];

        // Acceptance: a movement is requested with a reason, approved by SOMEONE ELSE, dispatched, scanned at the other end and confirmed there. The
        // register does not change until the receiving end confirms; then location and custodian change together, the old ones are remembered, the
        // movement is completed, and the trail is intact.
        $movement = $this->in(fn () => $svc->request($this->requester, [$asset->id], $to, 'Moving to the depot', now()->toDateString()));
        $this->assertSame(MovementStatus::Requested, $movement->status);

        try {
            $this->in(fn () => $svc->decide($this->requester, $movement, true));
            $this->fail('the requester cannot approve their own movement');
        } catch (ApprovalRefused) {
            $this->assertSame(MovementStatus::Requested, $movement->fresh()->status);
        }

        $movement = $this->in(fn () => $svc->decide($this->approver, $movement, true));
        $movement = $this->in(fn () => $svc->dispatch($this->requester, $movement, now()->addDays(2)->toDateString()));
        $this->assertSame(MovementStatus::InTransit, $movement->status);
        $this->assertSame($this->structure['location']->id, $asset->fresh()->location_id, 'still at the old place while in transit');

        $this->in(fn () => $svc->scan($this->receiver, $movement, $asset->asset_number));
        $counts = $this->in(fn () => $svc->complete($this->receiver, $movement));
        $this->assertSame(['applied' => 1, 'skipped' => 0, 'not_received' => 0], $counts);

        $fresh = $asset->fresh();
        $this->assertSame($this->other['location']->id, $fresh->location_id);
        $this->assertSame($this->other['custodian']->id, $fresh->custodian_id);
        $this->assertSame($this->structure['location']->id, $fresh->previous_location_id, 'the old place is remembered');
        $this->assertSame(MovementStatus::Completed, Movement::query()->forOrganisation($this->team->id)->findOrFail($movement->id)->status);
        $this->assertTrue($this->in(fn () => app(AuditLog::class)->verify($this->team->id)['ok']));
    }
}
