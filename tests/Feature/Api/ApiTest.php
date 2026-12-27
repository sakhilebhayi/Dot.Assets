<?php

namespace Tests\Feature\Api;

use App\Enums\Role;
use App\Models\ApiRequestLog;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\PersonalAccessToken;
use App\Models\RoleAssignment;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Notifications\SupportNotice;
use App\Services\Access\AccessResolver;
use App\Services\Api\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** The REST API (P11, spec section 31): who gets in, what they see, what they can write, and that nothing crosses an organisation. */
class ApiTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $s;

    /** @var array<string, mixed> */
    private array $sB;

    private Asset $assetA;

    private Asset $assetB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
        $this->s = $this->structure($this->team);
        $this->sB = $this->structure($this->team, 'B');
        $this->assetA = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Finance laptop', 'notes' => 'private note', 'department_id' => $this->s['department']->id, 'cost_centre_id' => $this->s['cost_centre']->id]);
        $this->assetB = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Stores scanner', 'department_id' => $this->sB['department']->id, 'cost_centre_id' => $this->sB['cost_centre']->id]);
        RateLimiter::clear('x');
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    /** @param  list<string>  $permissions */
    private function token(User $user, array $permissions = ['assets.view'], int $days = 30): string
    {
        return $this->inOrg(fn () => app(ApiTokens::class)->create($user, 'Test token', $permissions, $days)['plain']);
    }

    /** @param  array<string, mixed>  $data */
    private function api(string $method, string $uri, ?string $plain, array $data = []): TestResponse
    {
        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();

        return $this->json($method, '/api/v1'.$uri, $data, $plain === null ? [] : ['Authorization' => 'Bearer '.$plain]);
    }

    public function test_no_token_a_wrong_token_and_a_browser_session_are_all_refused(): void
    {
        $this->api('GET', '/assets', null)->assertUnauthorized();
        $this->api('GET', '/assets', '1|not-a-real-token')->assertUnauthorized();

        $this->actingAs($this->admin);
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/assets')->assertUnauthorized();
    }

    public function test_a_token_is_stored_as_a_hash_shown_once_and_the_audit_entry_never_holds_it(): void
    {
        $plain = $this->token($this->admin, ['assets.view']);
        $row = PersonalAccessToken::query()->latest('id')->firstOrFail();

        $this->assertSame($this->team->id, (int) $row->organisation_id);
        $this->assertNotSame($plain, $row->token);
        $this->assertStringNotContainsString(explode('|', $plain)[1], (string) json_encode($this->inOrg(fn () => AuditEntry::query()->get()->toArray())));
        $this->assertNotNull($this->inOrg(fn () => AuditEntry::query()->where('action', 'api.token.created')->first()));
        $this->assertTrue($row->expires_at->isFuture());
    }

    public function test_a_token_can_only_carry_what_the_owner_holds_and_the_api_offers(): void
    {
        $reader = $this->member($this->team, Role::Auditor);

        foreach ([['assets.create'], ['audit.view'], ['assets.view', 'access.manage'], []] as $permissions) {
            try {
                $this->inOrg(fn () => app(ApiTokens::class)->create($reader, 'Bad', $permissions, 30));
                $this->fail('A token with '.json_encode($permissions).' should have been refused.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('permissions', $e->errors());
            }
        }

        $this->expectException(ValidationException::class);
        $this->inOrg(fn () => app(ApiTokens::class)->create($reader, 'Too long', ['assets.view'], 400));
    }

    public function test_a_person_without_the_token_right_cannot_make_one_and_the_limit_is_ten(): void
    {
        $desk = $this->desk;
        $this->expectException(ValidationException::class);
        $this->inOrg(fn () => app(ApiTokens::class)->create($desk, 'No', ['support.view'], 30));
    }

    public function test_only_ten_live_tokens_per_person(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->token($this->admin);
        }

        $this->expectException(ValidationException::class);
        $this->token($this->admin);
    }

    public function test_the_list_pages_filters_sorts_and_searches_and_refuses_what_is_not_offered(): void
    {
        $plain = $this->token($this->admin);

        $r = $this->api('GET', '/assets', $plain)->assertOk()->assertHeader('X-API-Version', '1');
        $this->assertSame(2, $r->json('meta.total'));
        $this->assertSame(['page', 'per_page', 'total', 'last_page'], array_keys($r->json('meta')));

        $this->api('GET', '/assets?per_page=1&page=2', $plain)->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', '/assets?filter[department_id]='.$this->s['department']->id, $plain)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.description', 'Finance laptop');
        $this->api('GET', '/assets?q=scanner', $plain)->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', '/assets?q=%25', $plain)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', '/assets?sort=-asset_number', $plain)->assertOk();

        $this->api('GET', '/assets?per_page=500', $plain)->assertStatus(422);
        $this->api('GET', '/assets?filter[notes]=x', $plain)->assertStatus(422);
        $this->api('GET', '/assets?sort=notes', $plain)->assertStatus(422);
        $this->api('GET', '/assets?filter[department_id]=1;drop', $plain)->assertStatus(422);
    }

    public function test_a_record_shows_only_the_listed_fields(): void
    {
        $plain = $this->token($this->admin);
        $data = $this->api('GET', '/assets/'.$this->assetA->id, $plain)->assertOk()->json('data');

        $this->assertSame('Finance laptop', $data['description']);
        foreach (['notes', 'created_by', 'organisation_id', 'previous_custodian_id'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $data);
        }

        $this->api('GET', '/assets/999999', $plain)->assertNotFound();
    }

    public function test_nothing_crosses_an_organisation(): void
    {
        [$teamB, $ownerB] = $this->company('Other Ltd');
        $this->inOrg(fn () => RoleAssignment::query()->create(['user_id' => $ownerB->id, 'role' => Role::SystemAdministrator]), $teamB);
        $theirs = $this->approvedAsset($teamB, $ownerB, $this->member($teamB, Role::AssetManager), ['description' => 'Their secret server']);

        $plain = $this->token($this->admin);
        $this->api('GET', '/assets/'.$theirs->id, $plain)->assertNotFound();
        $this->assertNotContains('Their secret server', array_column($this->api('GET', '/assets', $plain)->json('data'), 'description'));

        // Their token sees only theirs, and cannot be pointed at ours.
        $theirToken = $this->inOrg(fn () => app(ApiTokens::class)->create($ownerB->fresh(), 'Theirs', ['assets.view'], 30)['plain'], $teamB);
        $descriptions = array_column($this->api('GET', '/assets', $theirToken)->json('data'), 'description');
        $this->assertSame(['Their secret server'], $descriptions);
        $this->api('GET', '/assets/'.$this->assetA->id, $theirToken)->assertNotFound();
    }

    public function test_a_token_for_a_department_sees_only_that_departments_assets(): void
    {
        $narrow = $this->member($this->team, Role::AssetManager, $this->s['department']->id);
        $plain = $this->token($narrow);

        $this->assertSame(['Finance laptop'], array_column($this->api('GET', '/assets', $plain)->json('data'), 'description'));
        $this->api('GET', '/assets/'.$this->assetB->id, $plain)->assertNotFound();
    }

    public function test_the_token_and_the_owners_role_must_both_allow_it(): void
    {
        $plain = $this->token($this->admin, ['assets.view']);
        $this->api('GET', '/locations', $plain)->assertForbidden();
        $this->api('POST', '/assets', $plain, ['description' => 'x'])->assertForbidden();

        $manager = $this->member($this->team, Role::AssetManager);
        $mine = $this->token($manager, ['assets.view']);
        $this->api('GET', '/assets', $mine)->assertOk();

        // Taking the role away takes the token's power with it, at once.
        $this->inOrg(fn () => RoleAssignment::query()->where('user_id', $manager->id)->delete());
        $this->api('GET', '/assets', $mine)->assertForbidden();
    }

    public function test_revoking_expiring_and_leaving_the_organisation_each_end_a_token(): void
    {
        $plain = $this->token($this->admin);
        $this->api('GET', '/me', $plain)->assertOk()->assertJsonPath('data.name', 'Test token');

        $row = PersonalAccessToken::query()->latest('id')->firstOrFail();
        $row->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->api('GET', '/me', $plain)->assertUnauthorized();

        $other = $this->token($this->admin);
        $this->inOrg(fn () => app(ApiTokens::class)->revoke($this->admin, PersonalAccessToken::query()->latest('id')->firstOrFail()));
        $this->api('GET', '/me', $other)->assertUnauthorized();

        $leaver = $this->member($this->team, Role::AssetManager);
        $gone = $this->token($leaver);
        $this->team->users()->detach($leaver);
        $this->api('GET', '/me', $gone)->assertUnauthorized();
    }

    public function test_another_person_cannot_revoke_your_token_without_the_right_to_manage_integrations(): void
    {
        $this->token($this->admin);
        $row = PersonalAccessToken::query()->latest('id')->firstOrFail();
        $someone = $this->member($this->team, Role::AssetManager);

        $this->expectException(HttpException::class);
        $this->inOrg(fn () => app(ApiTokens::class)->revoke($someone, $row));
    }

    public function test_the_organisation_wide_registers_stay_closed_to_a_department_only_token(): void
    {
        $narrow = $this->member($this->team, Role::AssetManager, $this->s['department']->id);
        $plain = $this->token($narrow, ['assets.view', 'verification.view', 'reconciliation.view']);

        $this->api('GET', '/verification-projects', $plain)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', '/exceptions', $plain)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', '/reconciliation-runs', $plain)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_structure_users_incidents_movements_and_reports_answer_and_users_show_no_email(): void
    {
        $plain = $this->token($this->admin, ['structure.view', 'access.view', 'support.view', 'movements.view', 'reports.view', 'integrations.tokens']);

        $this->api('GET', '/departments', $plain)->assertOk()->assertJsonFragment(['code' => 'FIN']);
        $this->api('GET', '/cost-centres', $plain)->assertOk()->assertJsonFragment(['code' => 'CC1']);
        $this->api('GET', '/locations', $plain)->assertOk()->assertJsonFragment(['code' => 'HQ']);

        $users = $this->api('GET', '/users', $plain)->assertOk();
        $this->assertNotEmpty($users->json('data'));
        $this->assertArrayNotHasKey('email', $users->json('data.0'));
        $this->assertArrayHasKey('roles', $users->json('data.0'));

        $this->api('GET', '/incidents', $plain)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', '/movements', $plain)->assertOk()->assertJsonCount(0, 'data');

        $reports = $this->api('GET', '/reports', $plain)->assertOk()->json('data');
        $this->assertContains('assets', array_column($reports, 'key'));

        $run = $this->api('GET', '/reports/assets?columns[]=asset_number&columns[]=description', $plain)->assertOk();
        $this->assertSame(2, $run->json('meta.total'));
        $this->api('GET', '/reports/assets?columns[]=password', $plain)->assertStatus(422);
        $this->api('GET', '/reports/no-such-report', $plain)->assertNotFound();
    }

    public function test_notifications_are_the_owners_own_and_can_be_read(): void
    {
        $plain = $this->token($this->admin, ['integrations.tokens']);
        $this->inOrg(function () {
            $this->admin->notify(new SupportNotice('automation.report', 'A title', 'A sentence.', url('/dashboard')));
            $this->desk->notify(new SupportNotice('automation.report', 'Not yours', 'Another.', url('/dashboard')));
        });

        $rows = $this->api('GET', '/notifications', $plain)->assertOk()->json('data');
        $titles = array_column($rows, 'title');
        $this->assertContains('A title', $titles);
        $this->assertNotContains('Not yours', $titles);

        $id = $rows[0]['id'];
        $this->api('POST', '/notifications/'.$id.'/read', $plain)->assertOk()->assertJsonPath('data.id', $id);
        $after = collect($this->api('GET', '/notifications', $plain)->json('data'))->firstWhere('id', $id);
        $this->assertNotNull($after['read_at']);
    }

    public function test_a_token_for_one_company_never_reads_the_notices_raised_in_another_company_the_same_person_belongs_to(): void
    {
        [$teamB] = $this->company('Other Ltd');
        $teamB->users()->attach($this->admin, ['role' => 'editor']);
        $this->inOrg(fn () => RoleAssignment::query()->create(['user_id' => $this->admin->id, 'role' => Role::SystemAdministrator]), $teamB);

        $this->inOrg(fn () => $this->admin->notify(new SupportNotice('automation.report', 'From company A', 'A sentence.', url('/dashboard'))));
        $this->inOrg(fn () => $this->admin->notify(new SupportNotice('automation.report', 'From company B', 'Another.', url('/dashboard'))), $teamB);

        $plainA = $this->token($this->admin, ['integrations.tokens']);
        $plainB = $this->inOrg(fn () => app(ApiTokens::class)->create($this->admin, 'B token', ['integrations.tokens'], 30)['plain'], $teamB);

        $a = collect($this->api('GET', '/notifications', $plainA)->assertOk()->json('data'));
        $b = collect($this->api('GET', '/notifications', $plainB)->assertOk()->json('data'));
        $this->assertContains('From company A', $a->pluck('title')->all());
        $this->assertNotContains('From company B', $a->pluck('title')->all());
        $this->assertSame(['From company B'], $b->pluck('title')->all());

        // Marking read is closed across the border too: company A's token cannot touch company B's notice.
        $this->api('POST', '/notifications/'.$b[0]['id'].'/read', $plainA)->assertNotFound();
        $this->api('POST', '/notifications/'.$b[0]['id'].'/read', $plainB)->assertOk();
    }

    public function test_registering_an_asset_goes_through_the_same_approval_and_says_it_came_from_the_api(): void
    {
        $plain = $this->token($this->admin, ['assets.create']);
        $body = ['description' => 'API-made printer', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'lifecycle' => 'registered', 'acquisition_cost' => '4500.50'];

        $r = $this->api('POST', '/assets', $plain, $body)->assertCreated();
        $this->assertTrue($r->json('data.pending_approval'));
        $this->assertSame(450050, $r->json('data.acquisition_cost_cents'));
        $this->assertSame('pending', $r->json('meta.approval'));

        $entry = $this->inOrg(fn () => AuditEntry::query()->where('action', 'asset.created')->orderByDesc('id')->firstOrFail());
        $this->assertSame('api', $entry->source);

        $this->api('POST', '/assets', $plain, ['description' => ''])->assertStatus(422)->assertJsonValidationErrors(['description']);
    }

    public function test_changing_an_asset_applies_plain_fields_and_turns_sensitive_ones_into_approvals(): void
    {
        $plain = $this->token($this->admin, ['assets.update']);
        $full = fn (array $with) => $with + ['description' => 'Finance laptop', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'acquisition_cost' => '15000', 'current_value' => '12000', 'department_id' => $this->s['department']->id, 'cost_centre_id' => $this->s['cost_centre']->id];

        $r = $this->api('PUT', '/assets/'.$this->assetA->id, $plain, $full(['manufacturer' => 'Dell']))->assertOk();
        $this->assertSame('Dell', $r->json('data.manufacturer'));
        $this->assertSame(0, $r->json('meta.approval_requests'));

        $this->api('PUT', '/assets/'.$this->assetA->id, $plain, $full(['department_id' => $this->sB['department']->id]))->assertStatus(422)->assertJsonValidationErrors(['reason']);

        $r = $this->api('PUT', '/assets/'.$this->assetA->id, $plain, $full(['department_id' => $this->sB['department']->id, 'reason' => 'Moved with the team']))->assertOk();
        $this->assertSame(1, $r->json('meta.approval_requests'));
        $this->assertSame($this->s['department']->id, (int) $this->assetA->fresh()->department_id);

        $this->api('PUT', '/assets/999999', $plain, $full([]))->assertNotFound();
    }

    public function test_a_department_token_cannot_change_an_asset_outside_its_department(): void
    {
        $narrow = $this->member($this->team, Role::AssetManager, $this->s['department']->id);
        $plain = $this->token($narrow, ['assets.update']);

        $this->api('PUT', '/assets/'.$this->assetB->id, $plain, ['description' => 'Hacked', 'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned'])->assertNotFound();
        $this->assertSame('Stores scanner', $this->assetB->fresh()->description);
    }

    public function test_the_rate_limit_answers_429_and_each_request_leaves_a_line_without_the_query_string(): void
    {
        config(['assets.api.per_minute' => 3]);
        RateLimiter::clear('token:'.PersonalAccessToken::query()->max('id'));
        $plain = $this->token($this->admin);
        RateLimiter::clear('token:'.PersonalAccessToken::query()->latest('id')->firstOrFail()->id);

        for ($i = 0; $i < 3; $i++) {
            $this->api('GET', '/assets?q=secret-term', $plain)->assertOk();
        }

        $this->api('GET', '/assets', $plain)->assertStatus(429);

        $line = ApiRequestLog::query()->latest('id')->firstOrFail();
        $this->assertSame('/api/v1/assets', $line->path);
        $this->assertSame(200, $line->status);
        $this->assertSame('GET', $line->method);
    }

    public function test_a_refused_call_is_in_the_security_log(): void
    {
        $plain = $this->token($this->admin, ['assets.view']);
        $before = SecurityEvent::query()->count();
        $this->api('GET', '/locations', $plain)->assertForbidden();
        $this->assertGreaterThan($before, SecurityEvent::query()->count());
    }

    public function test_the_description_is_public_complete_and_matches_the_routes(): void
    {
        $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json();
        $this->assertSame('3.0.3', $spec['openapi']);

        $documented = array_keys($spec['paths']);
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || $route->uri() === 'api/v1/openapi.json') {
                continue;
            }

            $path = '/'.substr($route->uri(), 7);
            $path = preg_replace('/\{(asset|key)\}/', '{id}', $path);
            $path = $route->uri() === 'api/v1/reports/{key}' ? '/reports/{key}' : $path;
            $this->assertTrue(in_array($path, $documented, true) || in_array(str_replace('{id}', '{key}', $path), $documented, true), $route->uri().' is not in the description');
        }
    }

    public function test_every_api_route_has_one_gate_and_a_token_and_the_doors_match_the_golden_file(): void
    {
        $doors = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || $route->uri() === 'api/v1/openapi.json') {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $gates = array_values(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'api.gate:')));
            $this->assertCount(1, $gates, $route->uri());
            $this->assertContains('auth:sanctum', $middleware, $route->uri());
            $this->assertTrue(count(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'))) >= 2, $route->uri().' needs a rate limit');
            $methods = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
            $doors[implode('|', $methods).' '.$route->uri()] = substr($gates[0], 9);
        }

        ksort($doors);
        $path = __DIR__.'/golden/api-doors.json';

        if (getenv('GOLDEN') === '1') {
            file_put_contents($path, json_encode($doors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }

        $this->assertSame(json_decode((string) file_get_contents($path), true), $doors);
    }

    public function test_the_documentation_page_and_token_screen_work_for_an_administrator_and_are_closed_to_others(): void
    {
        $this->actingAs($this->admin)->get('/integrations/api')->assertOk()->assertSee('/api/v1/assets');
        $this->actingAs($this->admin)->get('/integrations')->assertOk();

        $this->actingAs($this->requester)->get('/integrations/api')->assertForbidden();
        $this->actingAs($this->requester)->post('/integrations/tokens', ['name' => 'x', 'permissions' => ['assets.view'], 'days' => 30])->assertForbidden();
    }

    public function test_the_token_screen_shows_the_token_once_and_the_list_never_shows_it_again(): void
    {
        $r = $this->actingAs($this->admin)->post('/integrations/tokens', ['name' => 'Screen token', 'permissions' => ['assets.view'], 'days' => 30])->assertOk();
        preg_match('/id="new-token"[^>]*>([^<]+)</', $r->getContent(), $m);
        $plain = trim($m[1] ?? '');
        $this->assertNotSame('', $plain);
        $this->api('GET', '/me', $plain)->assertOk();

        $page = $this->actingAs($this->admin)->get('/integrations/api')->assertOk()->assertSee('Screen token');
        $this->assertStringNotContainsString(explode('|', $plain)[1], $page->getContent());
    }
}
