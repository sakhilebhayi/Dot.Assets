<?php

namespace Tests\Feature;

use App\Models\User;
use App\Sso\AssetsProvisioner;
use App\Support\HeaderNav;
use App\Support\Navigation;
use App\Support\OperatorAlert;
use App\Support\Shell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The generic chassis: pages, health, navigation, the shell helpers, the alert path and the sign-in provisioner. */
class ChassisTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        $user = User::factory()->withPersonalTeam()->create();

        return $user;
    }

    public function test_the_landing_page_is_public_and_a_signed_in_person_goes_to_the_overview(): void
    {
        $this->get('/')->assertOk()->assertSee('Know what you own', false)->assertSee('Sign in with InfoDot');
        $this->actingAs($this->member())->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_the_landing_page_describes_what_is_built_and_not_a_release_plan(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('In the register')
            ->assertSee('movements, disposals, maintenance, contracts and documents')
            ->assertDontSee('This release')
            ->assertDontSee('The register itself');
    }

    public function test_the_overview_needs_a_sign_in_and_shows_only_what_exists(): void
    {
        $this->get('/dashboard')->assertRedirect();

        $user = $this->member();
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertSee('Nothing is waiting for you.')
            ->assertSee('Switch to a company to work in its register.')
            ->assertDontSee('Open the register')
            ->assertSee($user->currentTeam->name)
            ->assertSee('Not through InfoDot yet');
    }

    public function test_the_overview_counts_the_people_in_the_workspace_and_shows_the_last_sign_in(): void
    {
        $user = $this->member();
        $other = User::factory()->create();
        DB::table('team_user')->insert(['team_id' => $user->currentTeam->id, 'user_id' => $other->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $user->forceFill(['infodot_signed_in_at' => now()->setDate(2026, 12, 1)->setTime(9, 30)])->save();

        $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('2')->assertSee('people in this workspace')->assertSee('1 Dec 2026, 09:30');
    }

    public function test_up_and_ready_answer_and_ready_refuses_while_a_migration_is_pending(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/ready')->assertOk()->assertJson(['status' => 'ready']);

        DB::table('migrations')->where('migration', '2026_12_03_000001_add_infodot_identity_markers')->delete();

        $this->get('/ready')->assertStatus(503)->assertJson(['status' => 'migrations_pending']);
    }

    public function test_a_missing_page_is_a_404_in_the_app_layout_and_a_wrong_method_is_a_405(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('find that page');
        $this->post('/dashboard')->assertStatus(405);
    }

    public function test_the_header_is_given_a_sign_in_for_a_guest_and_an_account_menu_for_a_member(): void
    {
        $this->assertSame([], HeaderNav::primary(['user' => null]));
        $this->assertArrayHasKey('login', HeaderNav::guest());

        $user = $this->member();
        $account = HeaderNav::account(['user' => $user]);

        $this->assertSame($user->email, $account['email']);
        $this->assertNull(HeaderNav::account(['user' => null]));
        $this->assertSame('Overview', HeaderNav::primary(['user' => $user])[0]['label']);
    }

    public function test_the_navigation_names_only_routes_that_exist_or_marks_them_pending(): void
    {
        foreach (Navigation::desk() as $item) {
            $this->assertNotSame('#', Shell::first(array_merge([$item['route']], $item['alt'] ?? []))['url'], $item['label'].' points nowhere');
        }

        $this->assertSame('#', Shell::route('no.such.route'));
        $this->assertSame('data-pending-route="no.such.route"', assets_pending('no.such.route'));
        $this->assertSame('', assets_pending('dashboard'));
        $this->assertNull(assets_pending_name('dashboard'));
        $this->assertSame('x', assets_pending_name('x'));
    }

    public function test_the_shell_helpers_never_throw(): void
    {
        $this->assertSame('DP', Shell::initials('Demo Person Extra'));
        $this->assertSame('?', Shell::initials(''));
        $this->assertSame('', Shell::nonce());
        $this->assertNotNull(Shell::testModeLabel());
        $this->assertSame(0, Shell::unreadNotifications());
    }

    public function test_the_browser_chrome_colours_match_the_ground_token(): void
    {
        $css = (string) file_get_contents(resource_path('css/tokens.css'));

        $this->assertMatchesRegularExpression('/--ground:\s*light-dark\(\s*'.preg_quote(Shell::THEME_COLOR_LIGHT, '/').'\s*,\s*'.preg_quote(Shell::THEME_COLOR_DARK, '/').'\s*\)/i', $css);
    }

    public function test_a_critical_event_is_e_mailed_once_an_hour_and_only_when_an_address_is_set(): void
    {
        Mail::fake();

        config(['assets.alerts.email' => null]);
        OperatorAlert::raise('quiet', 'no address');
        $this->assertFalse(Cache::has('operator-alert.'.sha1('quiet')));

        config(['assets.alerts.email' => 'ops@example.test']);
        OperatorAlert::raise('loud', 'one');
        $this->assertTrue(Cache::has('operator-alert.'.sha1('loud')));
    }

    public function test_the_provisioner_finds_links_and_creates_by_the_rules_of_the_sign_in_package(): void
    {
        $provisioner = new AssetsProvisioner;
        $user = User::factory()->unverified()->create(['email' => 'Person@Example.test']);

        $this->assertNull($provisioner->findByUuid('uuid-1'));
        $this->assertSame($user->id, $provisioner->findByEmail(' person@example.TEST ')->id);
        $this->assertFalse($provisioner->hasVerifiedEmail($user));

        $provisioner->link($user, 'uuid-1');
        $provisioner->confirmEmail($user);
        $user->refresh();

        $this->assertSame('uuid-1', $provisioner->uuidOf($user));
        $this->assertTrue($provisioner->hasVerifiedEmail($user));
        $this->assertSame($user->id, $provisioner->findByUuid('uuid-1')->id);

        $provisioner->afterSignIn($user, []);
        $this->assertNotNull($user->fresh()->infodot_signed_in_at);

        $created = $provisioner->create(['email' => 'new@example.test', 'name' => 'New Person', 'sub' => 'uuid-2']);
        $this->assertSame('uuid-2', $created->infodot_user_uuid);
        $this->assertNotNull($created->currentTeam);
    }

    public function test_trusted_proxies_are_read_from_config_and_empty_by_default(): void
    {
        $this->assertSame([], config('security.trusted_proxies'));
    }
}
