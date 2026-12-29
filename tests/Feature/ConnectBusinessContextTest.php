<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Enums\Role;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\EnsureOrganisation;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\Custodian;
use App\Models\Team;
use App\Models\User;
use App\Sso\AssetsProvisioner;
use App\Support\CurrentOrganisation;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Assets follow InfoDot while they work, and InfoDot's
 * changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through the sync the
 * older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its owner never is. When a
 * person leaves, nothing in the register changes: they stay the custodian, the verifier and the actor in history
 * wherever they were recorded. The public pages, the API, the progress polls and the photo addresses never follow.
 * With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use BuildsVerification;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check is not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'assets',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'assets',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks InfoDot gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    protected function tearDown(): void
    {
        $this->tearDownRegister();

        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function listed(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'assets',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->signedIn()->get(route('dashboard'));
    }

    /**
     * The person's browser session, for one request. A test keeps one application for all its requests, and the
     * guards would otherwise hand a later request the person as an earlier one left them; a real request starts new,
     * with the session guard.
     */
    private function signedIn(): static
    {
        Auth::forgetGuards();
        CurrentOrganisation::forgetCurrency();

        return $this->actingAs($this->user->fresh(), 'web');
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', $this->user->id)->value('role');
    }

    /**
     * A company with a register (ten people's worth of roles, a structure, assets), linked to InfoDot as Acme. The
     * person of this test becomes its verification officer, working in it.
     */
    private function acmeWithARegister(): Team
    {
        $this->setUpVerification(2);
        $this->team->forceFill(['infodot_team_uuid' => self::ACME])->save();

        $this->user->forceFill(['infodot_user_uuid' => null])->save();
        $this->verifier->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $this->user = $this->verifier->fresh();

        return $this->team;
    }

    /** The snapshot of one Livewire component on a page, as the browser holds it. */
    private function snapshot(TestResponse $page, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $component) {
                return $decoded;
            }
        }

        $this->fail("the $component component is not on the page");
    }

    /** A Livewire component on the person's own account page (one of Jetstream's), as the browser holds it. */
    private function sessionsForm(): string
    {
        return $this->snapshot($this->signedIn()->get(route('profile.show'))->assertOk(), 'profile.logout-other-browser-sessions-form');
    }

    /** A real Livewire update request (the test harness skips persistent middleware): the person pressing a button on that form. */
    private function press(string $snapshot): TestResponse
    {
        $this->signedIn();

        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'confirmLogout', 'params' => []]],
        ]]], ['X-Livewire' => 'true']);
    }

    /** Every Dot Connect cache key read or written while $work ran. */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'assets']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from ["`]team_user["`]/i', $sql) === 1));
    }

    /**
     * Everything the register holds, table by table, as it is now (the membership and session tables and the tables
     * a request writes to by itself are left out).
     *
     * @return array<string, string>
     */
    private function registerAsItIs(): array
    {
        $tables = ['assets', 'asset_changes', 'approval_requests', 'custodians', 'role_assignments', 'audit_entries', 'audit_chains',
            'verification_projects', 'verification_project_verifiers', 'verification_records', 'verification_discrepancies', 'departments', 'cost_centres', 'locations'];
        $state = [];

        foreach ($tables as $table) {
            // Rows are put in order here, by their own content: not every register table has an id column (audit_chains).
            $rows = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$table] = hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_assets_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('assets', $own['platform']);
        $this->assertSame((require config_path('ecosystem.php'))['infodot']['platform'], $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(function (): void {
            $this->open()->assertOk();
            $this->signedIn()->get(route('profile.show'))->assertOk();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has(FollowInfoDotContext::appliedKey($this->user)));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')], self::ACME);

        app(AssetsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        // What the sign-in already did is still done.
        $this->assertNotNull($this->user->fresh()->infodot_signed_in_at);
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('login'))->assertOk();
        $this->get(route('dashboard'))->assertRedirect();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_context_is_followed_on_signed_in_pages_and_their_livewire_updates_before_the_company_check(): void
    {
        $router = app('router');

        // Not in the web group: the home page, sign-in, the hand-off receiver and the unsubscribe link are in it.
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['api']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddleware());

        foreach (['dashboard', 'assets.index', 'verification.station', 'verification.sync', 'movements.scan', 'access.index', 'profile.show', 'teams.show', 'current-team.update'] as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $stack = $router->gatherRouteMiddleware($route);

            $this->assertContains(EnsureCompanyEntitled::class, $stack, $name);
            $this->assertContains(FollowBusinessContext::class, $stack, $name);
            $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $stack, true), array_search(FollowBusinessContext::class, $stack, true), $name);
        }

        // Every route that carries the company check carries the follow, and the other way round; and wherever the
        // register's own door (`organisation`) stands, the follow is ahead of it.
        foreach ($router->getRoutes() as $route) {
            $stack = $router->gatherRouteMiddleware($route);

            $this->assertSame(in_array(EnsureCompanyEntitled::class, $stack, true), in_array(FollowBusinessContext::class, $stack, true), $route->uri());

            if (in_array(EnsureOrganisation::class, $stack, true)) {
                $this->assertContains(FollowBusinessContext::class, $stack, $route->uri());
                $this->assertLessThan(array_search(EnsureOrganisation::class, $stack, true), array_search(FollowBusinessContext::class, $stack, true), $route->uri());
            }
        }

        // Livewire runs a page's persistent middleware in the page's own order, so the follow is first there too.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(FollowBusinessContext::class, $persistent);
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
    }

    public function test_public_and_machine_routes_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $api = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);
        $this->assertContains('api.v1.me', $api);
        $this->assertContains('dotconnect.events', $api);

        foreach (['home', 'health', 'ready', 'ecosystem.auth', 'sign-in', 'csp.report', 'notifications.unsubscribe', 'cookies', 'login', 'logout', 'dotsso.callback', 'dotsso.backchannel', ...$api, ...$livewire] as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }

        $fallback = collect($router->getRoutes()->getRoutes())->first(fn ($route) => $route->isFallback);
        $this->assertNotNull($fallback);
        $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($fallback));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives_and_no_register_role(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
        // Joining the company gives no role in its register: a System Administrator of the company still does that.
        $this->assertSame(0, DB::table('role_assignments')->where('user_id', $this->user->id)->count());
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_assets_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner', allowed: false), $this->listed(self::GLOBEX, 'Globex', 'admin', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_register_within_a_minute_and_nothing_in_it_changes(): void
    {
        $team = $this->acmeWithARegister();
        $project = $this->project();
        // The person is recorded in the register in every way a member can be: a custodian record is theirs, an asset
        // is in that custodian's care, they hold a role, are a verifier of a running project and have scanned in it.
        $custodian = $this->structure['custodian'];
        CurrentOrganisation::run($team->id, fn () => $custodian->forceFill(['user_id' => $this->user->id])->save());
        $this->signedIn()->postJson(route('verification.sync'), ['device' => 'dev-1', 'items' => [$this->scan($project, $this->assets[0]->barcode)]])->assertOk();
        $this->infodotSays([$this->listed(self::ACME, 'Acme Ltd', 'editor')]);
        $this->signedIn()->get(route('verification.index'))->assertOk()->assertSee('Year-end count');
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
        $before = $this->registerAsItIs();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        // The very page that applied the removal already refuses: the register is a company's, and they have none.
        $this->signedIn()->get(route('verification.index'))->assertForbidden()->assertSee('Choose a company')->assertDontSee('Year-end count');

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertNull(CurrentOrganisation::forUser($person));

        // Nothing in the register changed, byte for byte: not the assets, not who is custodian, not the roles, not
        // the project's verifiers, not the scan they made, not one line of history.
        $this->assertSame($before, $this->registerAsItIs());
        $this->assertSame($this->user->id, DB::table('custodians')->where('id', $custodian->id)->value('user_id'));
        $this->assertSame($custodian->id, DB::table('assets')->where('id', $this->assets[0]->id)->value('custodian_id'));
        $this->assertSame(1, DB::table('role_assignments')->where('organisation_id', $team->id)->where('user_id', $this->user->id)->count());
        $this->assertSame(1, DB::table('verification_project_verifiers')->where('project_id', $project->id)->where('user_id', $this->user->id)->count());
        $this->assertSame(1, DB::table('verification_records')->where('project_id', $project->id)->where('verified_by', $this->user->id)->count());
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('organisation_id', $team->id)->where('actor_id', $this->user->id)->count());
    }

    public function test_a_verifier_removed_in_infodot_cannot_go_on_sending_scans_from_a_station_left_open(): void
    {
        $this->acmeWithARegister();
        $project = $this->project();
        $this->infodotSays([$this->listed(self::ACME, 'Acme Ltd', 'editor')]);
        $this->signedIn()->postJson(route('verification.sync'), ['device' => 'dev-1', 'items' => [$this->scan($project, $this->assets[0]->barcode)]])->assertOk();
        $this->assertSame(1, DB::table('verification_records')->count());

        // No other page is opened: the station's own request is the one that follows.
        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->signedIn()->postJson(route('verification.sync'), ['device' => 'dev-1', 'items' => [$this->scan($project, $this->assets[1]->barcode)]])->assertForbidden();
        // The project is the company's, and they have no company now: it is not found for them.
        $this->signedIn()->getJson(route('verification.manifest', $project))->assertNotFound();

        $this->assertSame(1, DB::table('verification_records')->count());
        $this->assertSame(2, $this->hub->hits['context']);
    }

    public function test_an_api_token_of_someone_removed_stops_working_for_that_company(): void
    {
        $team = $this->acmeWithARegister();
        $token = CurrentOrganisation::run($team->id, fn () => $this->user->createToken('reader', ['assets.view']));
        $token->accessToken->forceFill(['organisation_id' => $team->id])->save();
        $this->infodotSays([]);

        $this->open()->assertOk();

        Auth::forgetGuards();
        $this->flushHeaders()->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
        // The token itself is not deleted or changed: it answers again if the person is added back.
        $this->assertSame(1, DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->count());
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::GLOBEX, 'Globex', 'editor')]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_the_only_removal_in_the_follow_is_the_syncs_own(): void
    {
        foreach (['Actions/Ecosystem/FollowInfoDotContext.php', 'Http/Middleware/FollowBusinessContext.php', 'Listeners/ApplyConnectEvent.php'] as $file) {
            $source = php_strip_whitespace(app_path($file)); // the code, without its comments

            foreach (['detach(', 'removeUser(', '->delete(', 'RemoveTeamMember', 'RoleAssignment', 'AuditLog', 'AssetChanges'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, "$file must leave removal to SyncTeamsFromInfoDot and the register alone");
            }
        }
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        $refusals = 0;
        Log::listen(function ($logged) use (&$refusals, $team): void {
            $refusals += $logged->message === 'InfoDot no longer lists a company this person owns locally.' && $logged->context === ['team_id' => $team->id, 'user_id' => $this->user->id] ? 1 : 0;
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        // The sync's own words for it, once: the existing path was taken, and it refused.
        $this->assertSame(1, $refusals);
        $this->assertSame([], $removals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_gets_the_least_this_app_has(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('editor', $this->role($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Three cache reads (was InfoDot unreachable just now, the answer the package holds, the fingerprint applied last) and no cache write.
        $this->assertCount(3, $keys);
        $this->assertSame([FollowBusinessContext::unreachableKey($this->user), FollowInfoDotContext::appliedKey($this->user)], [$keys[0], $keys[2]]);
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->listed('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_a_suspended_person_at_a_scan_station_is_told_they_are_signed_out_and_nothing_is_recorded(): void
    {
        $this->acmeWithARegister();
        $project = $this->project();
        $this->infodotSays([], null, 'suspended');

        $this->signedIn()->postJson(route('verification.sync'), ['device' => 'dev-1', 'items' => [$this->scan($project, $this->assets[0]->barcode)]])
            ->assertUnauthorized();

        $this->assertGuest('web');
        $this->assertSame(0, DB::table('verification_records')->count());
    }

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $form = $this->sessionsForm();

        $this->infodotSays([], null, 'unverified');
        $this->travel(61)->seconds();
        $response = $this->press($form);

        // The update is stopped before any component runs.
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('"components"', (string) $response->getContent());
        $this->assertGuest('web');
    }

    // ---- Livewire, the machine paths and the public routes ---------------------------------------

    public function test_a_livewire_action_follows_before_the_action_runs(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $form = $this->sessionsForm();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->press($form)->assertOk()->assertJsonStructure(['components']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(2, $this->hub->hits['context']);
    }

    public function test_jetstreams_pages_follow_too(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->signedIn()->get(route('profile.show'))->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_progress_polls_and_the_photo_addresses_are_passed_straight_through(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([]); // InfoDot no longer lists the company: a followed request would remove the person
        $router = app('router');

        $keys = $this->connectCacheKeys(function () use ($router): void {
            foreach (FollowBusinessContext::MACHINE_PATHS as $name) {
                $route = $router->getRoutes()->getByName($name);
                $this->assertNotNull($route, $name);
                // The address is inside the signed-in group and behind the register's own doors, which answer from the database.
                $stack = $router->gatherRouteMiddleware($route);
                $this->assertContains(FollowBusinessContext::class, $stack, $name);
                $this->assertContains(EnsureOrganisation::class, $stack, $name);
                $this->assertNotEmpty(array_filter($stack, fn ($m) => is_string($m) && str_contains($m, 'RequiresPermission:')), $name);
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $name);

                $this->assertSame('passed', $this->throughTheMiddleware($route)->getContent(), $name);
            }
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        // The same request at any other address in the group follows.
        $this->throughTheMiddleware($router->getRoutes()->getByName('verification.sync'));
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_progress_polls_do_not_wait_on_an_infodot_that_is_down(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        $this->throughTheMiddleware(app('router')->getRoutes()->getByName('imports.status'));
        $this->throughTheMiddleware(app('router')->getRoutes()->getByName('reconciliation.runs.status'));

        $this->assertSame([], $this->hub->requests);
        $this->assertFalse(Cache::has(FollowBusinessContext::unreachableKey($this->user)));
    }

    public function test_the_pages_own_polls_are_the_two_named_and_nothing_else_polls(): void
    {
        // resources/js/app.js polls whatever address a page names in data-poll-url; only these two pages name one.
        $polling = [];
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));

        foreach ($views as $view) {
            $source = (string) file_get_contents($view->getPathname());
            $this->assertStringNotContainsString('wire:poll', $source, $view->getPathname());

            if (preg_match_all('/data-poll-url="\{\{\s*route\(\'([^\']+)\'/', $source, $found) > 0) {
                array_push($polling, ...$found[1]);
            }
        }

        sort($polling);
        $this->assertSame(['imports.status', 'reconciliation.runs.status'], $polling, 'a new poll follows on every tick until it is named in FollowBusinessContext::MACHINE_PATHS on purpose');
        $this->assertContains('imports.status', FollowBusinessContext::MACHINE_PATHS);
        $this->assertContains('reconciliation.runs.status', FollowBusinessContext::MACHINE_PATHS);
    }

    /** One request by the signed-in person, with the browser session, handed straight to the middleware as if it had arrived at $route. */
    private function throughTheMiddleware(RoutingRoute $route): Response
    {
        Auth::forgetGuards();
        Auth::guard('web')->setUser($this->user->fresh());

        $request = Request::create('/'.preg_replace('/\{[^}]+\}/', '1', $route->uri()), $route->methods()[0]);
        $request->setLaravelSession(app('session.store'));
        $request->setRouteResolver(fn () => $route);

        return app(FollowBusinessContext::class)->handle($request, fn () => response('passed'));
    }

    public function test_public_and_machine_endpoints_do_no_work_even_for_a_signed_in_member_or_a_remembered_browser(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]); // a followed request would remove the person
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;

        $visit = function (): void {
            $this->get(route('terms.show'))->assertOk();
            $this->get(route('policy.show'))->assertOk();
            $this->get(route('cookies'))->assertOk();
            $this->get('/');
            $this->get('/up');
            $this->get('/ready');
            $this->get(route('sign-in'));
            $this->get('/no-such-page')->assertNotFound();
            // Each refuses in its own way (no signature, no token, wrong origin): what matters is that none of them follows.
            $this->get(route('notifications.unsubscribe', ['user' => $this->user->id, 'category' => 'register']));
            $this->post(route('notifications.unsubscribe', ['user' => $this->user->id, 'category' => 'register']));
            $this->post(route('ecosystem.auth'), ['token' => 'nothing']);
            $this->get('/auth/ecosystem');
            $this->postJson(route('csp.report'), ['csp-report' => ['blocked-uri' => 'https://example.test']]);
            $this->getJson('/api/v1/openapi.json');
            $this->getJson('/api/v1/me');
            $this->getJson('/api/v1/assets');
            $this->getJson('/api/connect/v1/health');
        };

        $keys = $this->connectCacheKeys(function () use ($visit, $recaller): void {
            // A browser that carries a "remember me" cookie from this site, and no session.
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller);
            $visit();

            // A member of the company, signed in.
            $this->signedIn();
            $visit();
        });

        $this->assertSame([], array_values(array_filter($keys, fn (string $key) => ! str_starts_with($key, 'dotconnect:jwks'))), 'no cache read or write for the person');
        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_request_with_an_api_token_does_not_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $token = $this->user->createToken('reader', ['assets.view'])->plainTextToken;

        $this->withToken($token)->get(route('dashboard'));
        $this->withToken($token)->getJson('/api/v1/me');

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $globex = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Globex', 'personal_team' => false, 'infodot_team_uuid' => self::GLOBEX]);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(AssetsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
        $this->assertNotNull($this->user->fresh()->infodot_signed_in_at);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(AssetsProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(AssetsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
        $this->assertNotNull($this->user->fresh()->infodot_signed_in_at);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once_with_the_register_untouched(): void
    {
        $team = $this->acmeWithARegister();
        $this->project();
        $this->infodotSays([$this->listed(self::ACME, 'Acme Ltd', 'editor')]);
        $this->signedIn()->get(route('verification.index'))->assertOk()->assertSee('Year-end count');
        $before = $this->registerAsItIs();

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame($before, $this->registerAsItIs());
        // No page was opened in between, and InfoDot is not asked again: the next page already refuses.
        $asked = $this->hub->hits['context'];
        $this->flushHeaders();
        $this->signedIn()->get(route('verification.index'))->assertForbidden()->assertDontSee('Year-end count');
        $this->assertSame($asked, $this->hub->hits['context']);
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'assets']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $team = $this->acmeWithARegister();
        $before = $this->registerAsItIs();

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($before, $this->registerAsItIs());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'assets', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
