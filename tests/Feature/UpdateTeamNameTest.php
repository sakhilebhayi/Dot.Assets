<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\UpdateTeamNameForm;
use Livewire\Livewire;
use Tests\TestCase;

/** Companies come from InfoDot: the owner cannot rename one here (round 3 review). */
class UpdateTeamNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_names_cannot_be_changed_here(): void
    {
        $this->actingAs($user = User::factory()->withPersonalTeam()->create());
        $before = $user->currentTeam->name;

        Livewire::test(UpdateTeamNameForm::class, ['team' => $user->currentTeam])
            ->set(['state' => ['name' => 'Test Team']])
            ->call('updateTeamName')
            ->assertForbidden();

        $this->assertSame($before, $user->currentTeam->fresh()->name);
    }
}
