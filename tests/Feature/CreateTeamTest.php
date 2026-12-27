<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\CreateTeamForm;
use Livewire\Livewire;
use Tests\TestCase;

class CreateTeamTest extends TestCase
{
    use RefreshDatabase;

    /** EA round 2 F1: companies come from InfoDot, so a person cannot make one here (see RemediationRoundTwoTest). */
    public function test_teams_cannot_be_created_here(): void
    {
        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        Livewire::test(CreateTeamForm::class)
            ->set(['state' => ['name' => 'Test Team']])
            ->call('createTeam')
            ->assertForbidden();

        $this->assertCount(1, $user->fresh()->ownedTeams);
    }
}
