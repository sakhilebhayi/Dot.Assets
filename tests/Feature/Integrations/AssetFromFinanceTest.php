<?php

namespace Tests\Feature\Integrations;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\AssetChange;
use App\Models\AssetSource;
use App\Models\Team;
use App\Models\User;
use App\Services\Register\ApprovalWorkflow;
use App\Support\CurrentOrganisation;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/**
 * Equipment delivered on an order in Dot.Finance opens the register form with its details filled in. Opening changes nothing; saving asks Dot.Finance again, a second
 * person still approves, and a line is never registered more often than it was delivered. Off by default.
 */
class AssetFromFinanceTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const PERSON = '22222222-2222-4222-8222-222222222222';

    private const LINE = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private FakeHub $hub;

    private Team $team;

    private User $admin;

    /** @var array<string, mixed>|null what Dot.Finance answers; null is "not found" */
    private ?array $line;

    /** @var list<Request> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['assets.from_finance.enabled' => true, 'ecosystem.infodot.entitlement_check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'assets', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);

        $this->hub = (new FakeHub)->install();
        $this->hub->platforms[] = ['key' => 'finance', 'name' => 'Dot.Finance', 'url' => 'https://finance.hub.test', 'calls' => []];
        $this->hub->elsewhere = function (Request $request) {
            $this->asked[] = $request;

            return $this->line === null ? Http::response(['error' => 'not_found'], 404) : Http::response(['company_uuid' => self::COMPANY, 'equipment' => $this->line]);
        };
        $this->line = ['uuid' => self::LINE, 'description' => 'Label printer', 'delivered' => 2, 'delivered_on' => now()->subDays(3)->toDateString(), 'supplier' => 'Acme Supplies', 'order_number' => 'PO-0007', 'currency' => 'ZAR', 'unit_price_cents' => 250_050, 'price_includes_vat' => false];

        [$this->team] = $this->company();
        $this->team->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $this->admin = $this->person(Role::SystemAdministrator, self::PERSON);
    }

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    private function person(Role $role, ?string $uuid = null, ?int $department = null): User
    {
        $user = $this->member($this->team, $role, $department);
        $user->forceFill(['infodot_user_uuid' => $uuid ??= (string) Str::uuid()])->save();
        $this->hub->person($uuid, self::COMPANY);

        return $user->fresh();
    }

    private function open(?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->admin)->get('/assets/new/from-finance/'.self::LINE);
    }

    /** @param  array<string, mixed>  $over */
    private function save(int $unit = 1, array $over = [], ?User $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->admin)->post('/assets/new/from-finance/'.self::LINE, $over + [
            'company' => $this->team->id, 'unit' => $unit, 'description' => 'Label printer', 'acquisition_cost' => '2500.50', 'supplier' => 'Acme Supplies', 'purchase_order' => 'PO-0007',
            'depreciation_method' => 'none', 'status' => 'active', 'condition' => 'good', 'ownership' => 'owned', 'lifecycle' => 'received',
        ]);
    }

    /** @return list<int|null> */
    private function units(): array
    {
        return AssetSource::query()->forOrganisation($this->team->id)->orderBy('id')->pluck('unit_no')->all();
    }

    private function assets(): int
    {
        return Asset::query()->forOrganisation($this->team->id)->count();
    }

    public function test_opening_the_link_fills_in_the_form_and_changes_nothing(): void
    {
        $this->open()->assertOk()->assertSee('From Dot.Finance: 1 of 2 delivered')->assertSee('value="Label printer"', false)->assertSee('value="Acme Supplies"', false)->assertSee('value="PO-0007"', false)
            ->assertSee('value="2500.50"', false)->assertSee('value="'.$this->line['delivered_on'].'"', false)->assertSee('without VAT')->assertSee('<option value="received" selected', false);

        $this->assertSame([0, []], [$this->assets(), $this->units()]);
        $this->assertStringEndsWith('/api/connect/v1/equipment/'.self::LINE, $this->asked[0]->url());
        $this->assertStringStartsWith('Bearer ', $this->asked[0]->header('Authorization')[0]);
    }

    public function test_each_one_delivered_is_registered_once_and_waits_for_approval(): void
    {
        $this->save(1, ['serial_number' => 'A1'])->assertRedirect('/assets/new/from-finance/'.self::LINE);
        $this->open()->assertSee('2 of 2 delivered');
        $this->save(1)->assertSessionHasErrors('company');
        $this->assertSame([1, [1]], [$this->assets(), $this->units()], 'the form sent twice makes one asset');

        $last = $this->save(2, ['serial_number' => 'A2']);
        $asset = Asset::query()->forOrganisation($this->team->id)->latest('id')->firstOrFail();
        $last->assertRedirect(route('assets.show', $asset));
        $this->assertTrue($asset->pending_approval);
        $this->assertSame(250_050, $asset->acquisition_cost_cents);
        $this->assertSame(['dot.finance'], AssetChange::query()->forOrganisation($this->team->id)->where('asset_id', $asset->id)->distinct()->pluck('source')->all());

        $this->open()->assertOk()->assertSee('All 2 that were delivered are already in the register.');
        $this->save(3)->assertSessionHasErrors('company');
        $this->assertSame([2, [1, 2]], [$this->assets(), $this->units()]);
    }

    public function test_one_that_was_turned_down_can_be_registered_again_and_one_that_was_archived_later_cannot(): void
    {
        $this->line['delivered'] = 1;
        $this->save()->assertSessionHasNoErrors();
        $approver = $this->person(Role::SystemAdministrator);
        $first = Asset::query()->forOrganisation($this->team->id)->firstOrFail();
        $decide = fn (Asset $asset, bool $yes) => CurrentOrganisation::run($this->team->id, fn () => app(ApprovalWorkflow::class)->decide($approver, $asset->approvals()->firstOrFail(), $yes, 'Checked'));

        $this->open()->assertSee('already in the register');
        $decide($first, false);
        $this->open()->assertSee('name="unit" value="1"', false);
        $this->save(1, ['lifecycle' => 'planned'])->assertSessionHasNoErrors();
        $this->assertSame([null, 1], $this->units());

        $second = Asset::query()->forOrganisation($this->team->id)->latest('id')->firstOrFail();
        $decide($second, true);
        $this->actingAs($this->admin)->post(route('assets.archive', $second), ['reason' => 'Sold'])->assertSessionHasNoErrors();
        $this->assertTrue($second->fresh()->isArchived());
        $this->open()->assertSee('This one is already in the register.');
    }

    public function test_saving_asks_dot_finance_again(): void
    {
        $this->open()->assertOk();
        $this->line = null;
        $this->save()->assertSessionHasErrors('company');
        $this->hub->elsewhere = fn () => Http::response('', 500);
        $this->save()->assertSessionHasErrors('company');
        $this->open()->assertOk()->assertSee('could not be reached');
        $this->assertSame(0, $this->assets());
    }

    public function test_what_dot_finance_will_not_show_this_person_is_not_shown_here(): void
    {
        $this->line = null;
        $this->open()->assertOk()->assertSee('no delivered equipment for this link that you can see')->assertDontSee('Label printer');

        $this->hub->refuse = ['error' => 'invalid_grant'];
        Cache::flush();
        $this->open()->assertOk()->assertSee('could not be reached');
    }

    public function test_an_answer_about_something_else_is_refused_and_words_are_escaped(): void
    {
        $this->line['description'] = '<script>x</script>';
        $this->open()->assertOk()->assertDontSee('<script>x</script>', false);
        $this->line['uuid'] = (string) Str::uuid();
        $this->open()->assertOk()->assertSee('could not be reached');
    }

    public function test_an_order_in_another_currency_brings_no_amount(): void
    {
        $this->line['currency'] = 'USD';
        $this->open()->assertOk()->assertSee('value="PO-0007"', false)->assertDontSee('2500.50')->assertDontSee('without VAT');
    }

    public function test_switching_company_in_between_saves_nothing(): void
    {
        $this->save(1, ['company' => $this->team->id + 99])->assertSessionHasErrors('company');
        $this->assertSame(0, $this->assets());
    }

    public function test_a_failed_save_leaves_no_trace_of_the_source(): void
    {
        $this->save(1, ['description' => ''])->assertSessionHasErrors('description');
        $department = $this->structure($this->team)['department'];
        $narrowed = $this->person(Role::AssetManager, null, $department->id);
        $this->save(1, [], $narrowed)->assertSessionHasErrors('department_id');
        $this->assertSame([0, []], [$this->assets(), $this->units()]);
    }

    public function test_only_someone_who_may_register_assets_can_open_it(): void
    {
        $viewer = $this->person(Role::ReadOnly);
        $this->open($viewer)->assertForbidden();
        $this->save(1, [], $viewer)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get('/assets/new/from-finance/'.self::LINE)->assertRedirect();
        $this->assertSame([], $this->asked);
    }

    public function test_either_switch_closes_it(): void
    {
        foreach (['assets.from_finance.enabled', 'dotconnect.enabled'] as $switch) {
            config([$switch => false]);
            $this->open()->assertNotFound();
            $this->save()->assertNotFound();
            config([$switch => true]);
        }
        $this->actingAs($this->admin)->get(route('assets.create'))->assertOk()->assertDontSee('From Dot.Finance');
        $this->assertSame([], $this->asked);
    }
}
