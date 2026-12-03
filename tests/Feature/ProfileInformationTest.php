<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\UpdateProfileInformationForm;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileInformationTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_profile_information_is_available(): void
    {
        $this->actingAs($user = User::factory()->create());

        $component = Livewire::test(UpdateProfileInformationForm::class);

        $this->assertEquals($user->name, $component->state['name']);
        $this->assertEquals($user->email, $component->state['email']);
    }

    public function test_profile_information_can_be_updated(): void
    {
        $this->actingAs($user = User::factory()->create());

        Livewire::test(UpdateProfileInformationForm::class)
            ->set('state', ['name' => 'Test Name', 'email' => 'test@example.com'])
            ->call('updateProfileInformation');

        $this->assertEquals('Test Name', $user->fresh()->name);
        $this->assertEquals('test@example.com', $user->fresh()->email);
    }

    public function test_with_central_sign_in_on_the_email_cannot_be_changed_here_and_the_form_says_why(): void
    {
        config(['dotsso.enabled' => true]);
        $this->actingAs($user = User::factory()->create(['email' => 'mine@example.test']));

        Livewire::test(UpdateProfileInformationForm::class)
            ->assertSee('comes from your InfoDot account')
            ->set('state', ['name' => 'New Name', 'email' => 'someone-else@example.test'])
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);

        $this->assertSame('mine@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);

        // The name still changes, and resending the same address (any case) is not a change.
        Livewire::test(UpdateProfileInformationForm::class)
            ->set('state', ['name' => 'New Name', 'email' => 'Mine@Example.test'])
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertSame('New Name', $user->fresh()->name);
        $this->assertSame('mine@example.test', $user->fresh()->email);
    }
}
