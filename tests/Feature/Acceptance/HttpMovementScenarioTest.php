<?php

namespace Tests\Feature\Acceptance;

use App\Enums\MovementStatus;
use App\Models\Movement;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

/**
 * Scenario 5 (move asset) through the web forms and routes, the way a person does it: the requester files it, cannot approve their own, someone else can. The service-level
 * scenario (MovementScenarioTest) proves the whole life of a movement; this proves the front door, the policy and the refusal are wired to it (EA review F3).
 */
class HttpMovementScenarioTest extends TestCase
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

    private function as(User $user): static
    {
        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();

        return $this->actingAs($user);
    }

    public function test_a_movement_is_requested_on_the_form_and_the_requester_cannot_approve_it_but_someone_else_can(): void
    {
        $asset = $this->inService();

        $this->as($this->requester)->post(route('movements.store'), [
            'assets' => $asset->asset_number, 'to_location_id' => $this->other['location']->id, 'to_custodian_id' => $this->other['custodian']->id,
            'reason' => 'Moving to the depot', 'planned_on' => now()->toDateString(),
        ])->assertRedirect();

        $movement = CurrentOrganisation::run($this->team->id, fn () => Movement::query()->latest('id')->firstOrFail());
        $this->assertSame(MovementStatus::Requested, $movement->status);

        $this->as($this->requester)->post(route('movements.decide', $movement), ['decision' => 'approve'])
            ->assertSessionHasErrors(['movement' => 'You cannot approve or reject your own movement request. Someone else has to decide it.']);
        $this->assertSame(MovementStatus::Requested, $movement->fresh()->status, 'the refused attempt changed nothing');

        $this->as($this->approver)->post(route('movements.decide', $movement), ['decision' => 'approve'])->assertSessionHas('status');
        $this->assertSame(MovementStatus::Approved, $movement->fresh()->status);
        $this->assertSame($this->structure['location']->id, $asset->fresh()->location_id, 'approving does not move the asset');
    }

    public function test_someone_without_the_right_to_approve_is_refused_at_the_door(): void
    {
        $asset = $this->inService();
        $this->as($this->requester)->post(route('movements.store'), [
            'assets' => $asset->asset_number, 'to_location_id' => $this->other['location']->id, 'reason' => 'Moving', 'planned_on' => now()->toDateString(),
        ])->assertRedirect();
        $movement = CurrentOrganisation::run($this->team->id, fn () => Movement::query()->latest('id')->firstOrFail());

        $this->as($this->auditor)->post(route('movements.decide', $movement), ['decision' => 'approve'])->assertForbidden();
        $this->assertSame(MovementStatus::Requested, $movement->fresh()->status);
    }
}
