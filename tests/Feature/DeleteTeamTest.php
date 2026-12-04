<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\DeleteTeamForm;
use Livewire\Livewire;
use Tests\TestCase;

/** A company is removed on the InfoDot side, never from a Jetstream screen here (round 3 review). */
class DeleteTeamTest extends TestCase
{
    use RefreshDatabase;

    public function test_teams_cannot_be_deleted_here_even_by_their_owner(): void
    {
        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        $user->ownedTeams()->save($team = Team::factory()->make(['personal_team' => false]));
        $team->users()->attach($otherUser = User::factory()->create(), ['role' => 'test-role']);

        Livewire::test(DeleteTeamForm::class, ['team' => $team->fresh()])->call('deleteTeam')->assertForbidden();

        $this->assertNotNull($team->fresh());
        $this->assertCount(1, $otherUser->fresh()->teams);
    }

    public function test_personal_teams_cant_be_deleted(): void
    {
        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        Livewire::test(DeleteTeamForm::class, ['team' => $user->currentTeam])->call('deleteTeam')->assertForbidden();

        $this->assertNotNull($user->currentTeam->fresh());
    }
}
