<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Jetstream\Http\Livewire\TeamMemberManager;
use Livewire\Livewire;
use Tests\TestCase;

class InviteTeamMemberTest extends TestCase
{
    use RefreshDatabase;

    public function test_nobody_can_invite_an_address_into_a_company_from_here(): void
    {
        Mail::fake();

        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        Livewire::test(TeamMemberManager::class, ['team' => $user->currentTeam])
            ->set('addTeamMemberForm', [
                'email' => 'test@example.com',
                'role' => 'admin',
            ])->call('addTeamMember')->assertForbidden();

        Mail::assertNothingSent();
        $this->assertCount(0, $user->currentTeam->fresh()->teamInvitations);
    }

    public function test_the_team_page_with_its_member_and_invitation_screens_is_closed(): void
    {
        $this->actingAs($user = User::factory()->withPersonalTeam()->create());

        $this->get(route('teams.show', $user->currentTeam))->assertForbidden();
    }
}
