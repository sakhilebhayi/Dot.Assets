<?php

namespace Tests\Feature\Search;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Location;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\Search\GlobalSearch;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** Global search (P10, spec section 41): what it finds, and that it only finds what the person may see. */
class GlobalSearchTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    private Asset $laptop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
        $s = $this->structure($this->team);
        $this->laptop = $this->approvedAsset($this->team, $this->admin, $this->assetManager, [
            'description' => 'Zebra label printer', 'barcode' => 'BC-77001', 'rfid_tag' => 'RFID-ABC-9', 'serial_number' => 'SN-998877', 'manufacturer' => 'Acme Print',
            'department_id' => $s['department']->id, 'cost_centre_id' => $s['cost_centre']->id, 'location_id' => $s['location']->id, 'custodian_id' => $s['custodian']->id,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    private function find(string $term, $who = null): array
    {
        return $this->inOrg(fn () => app(GlobalSearch::class)->run($who ?? $this->admin, $term));
    }

    /** @return list<string> */
    private function keys(array $groups): array
    {
        return array_map(fn ($g) => $g['key'], $groups);
    }

    public function test_an_asset_is_found_by_each_of_its_identifiers_and_by_what_describes_it(): void
    {
        foreach (['bc-77001', 'RFID-ABC', 'sn-9988', 'zebra', 'acme print', $this->laptop->asset_number] as $term) {
            $groups = $this->find($term);
            $this->assertSame(['assets'], array_slice($this->keys($groups), 0, 1), $term);
            $this->assertStringContainsString($this->laptop->asset_number, $groups[0]['items'][0]['title'], $term);
        }
    }

    public function test_an_asset_is_found_by_its_location_cost_centre_and_responsible_person_and_says_why(): void
    {
        $by = [
            'Head office' => 'Location', 'CC1' => 'Cost centre', 'Pat Custodian' => 'Responsible',
        ];

        foreach ($by as $term => $label) {
            $groups = $this->find($term);
            $this->assertSame('assets', $groups[0]['key'], $term);
            $this->assertStringContainsString($label, (string) $groups[0]['items'][0]['matched'], $term);
        }
    }

    public function test_tickets_references_and_project_names_are_found_in_their_own_groups(): void
    {
        $call = $this->logCall($this->requester, ['title' => 'Printer jam on floor two']);
        $change = $this->change();

        $groups = $this->find($call->reference);
        $this->assertContains('support', $this->keys($groups));
        $this->assertSame(route('support.show', $call), collect($groups)->firstWhere('key', 'support')['items'][0]['url']);

        $this->assertContains('changes', $this->keys($this->find($change->reference)));
        $this->assertContains('support', $this->keys($this->find('floor two')));
    }

    public function test_a_search_cannot_match_everything_with_a_wildcard(): void
    {
        $this->assertSame([], $this->find('%%'));
        $this->assertSame([], $this->find('_a_'));
        $this->assertSame([], $this->find('a'), 'one character is too short');
        $this->assertSame([], $this->find('   '));
    }

    public function test_the_term_is_cleaned_and_limited(): void
    {
        $this->assertSame('a b', GlobalSearch::clean("  a \n  b  "));
        $this->assertSame(GlobalSearch::MAX, mb_strlen(GlobalSearch::clean(str_repeat('x', 500))));
    }

    public function test_a_person_only_finds_what_their_role_covers(): void
    {
        $call = $this->logCall($this->requester);
        $other = $this->logCall($this->other, ['title' => 'Somebody else laptop']);

        // A service engineer holds no register permission: no assets, but the calls they work are theirs to find.
        $this->assertNotContains('assets', $this->keys($this->find('zebra', $this->engineer)));
        $this->assertContains('support', $this->keys($this->find($call->reference, $this->engineer)));

        // A requester finds their own call and not somebody else's.
        $this->assertContains('support', $this->keys($this->find($call->reference, $this->requester)));
        $this->assertNotContains('support', $this->keys($this->find($other->reference, $this->requester)));
        $this->assertNotContains('changes', $this->keys($this->find('anything', $this->requester)));
    }

    public function test_a_department_manager_finds_only_assets_of_their_own_department(): void
    {
        $s2 = $this->structure($this->team, 'B');
        $outsider = $this->member($this->team, Role::DepartmentManager, $s2['department']->id);

        $this->assertSame([], $this->find('zebra', $outsider));
        $this->assertSame('assets', $this->find('zebra', $this->assetManager)[0]['key']);
    }

    public function test_nothing_from_another_company_is_ever_found(): void
    {
        [$team2, $owner2] = $this->company('Globex');
        $other = $this->approvedAsset($team2, $owner2, $this->member($team2, Role::AssetManager), ['description' => 'Zebra scanner of Globex']);
        CurrentOrganisation::run($team2->id, fn () => RoleAssignment::query()->create(['user_id' => $owner2->id, 'role' => Role::SystemAdministrator]));

        $mine = $this->find('zebra');
        $this->assertCount(1, $mine[0]['items']);
        $this->assertStringNotContainsString('Globex', json_encode($mine));
        $theirs = $this->inOrg(fn () => app(GlobalSearch::class)->run($owner2->fresh(), 'zebra'), $team2);
        $this->assertStringContainsString($other->asset_number, json_encode($theirs));
        $this->assertStringNotContainsString('Zebra label printer', json_encode($theirs));
    }

    public function test_the_page_opens_the_one_asset_an_identifier_names_and_lists_everything_else(): void
    {
        $this->actingAs($this->assetManager)->get(route('search.index', ['q' => 'BC-77001']))->assertRedirect(route('assets.show', $this->laptop));
        $this->actingAs($this->assetManager)->get(route('search.index', ['q' => 'BC-77001', 'go' => 0]))->assertOk()->assertSee('Zebra label printer');
        $this->actingAs($this->assetManager)->get(route('search.index', ['q' => 'zebra']))->assertOk()->assertSee('Assets')->assertSee($this->laptop->asset_number);
        $this->actingAs($this->assetManager)->get(route('search.index', ['q' => 'nothing-like-this']))->assertOk()->assertSee('Nothing found');
        $this->actingAs($this->assetManager)->get(route('search.index', ['q' => 'a']))->assertOk()->assertSee('at least 2');
        $this->actingAs($this->assetManager)->get(route('search.index'))->assertOk()->assertSee('Type something');
    }

    public function test_two_assets_with_the_same_serial_do_not_redirect(): void
    {
        $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Second printer', 'serial_number' => 'SN-998877']);

        $this->actingAs($this->assetManager)->get(route('search.index', ['q' => 'SN-998877']))->assertOk()->assertSee('Second printer')->assertSee('Zebra label printer');
    }

    public function test_the_search_menu_and_page_are_open_to_anyone_with_a_role_and_closed_to_everyone_else(): void
    {
        $this->actingAs($this->requester)->get(route('search.index'))->assertOk();
        $nobody = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);
        $this->actingAs($nobody)->get(route('search.index'))->assertStatus(403);
    }

    public function test_locations_cost_centres_and_custodians_of_another_company_never_lead_to_an_asset(): void
    {
        [$team2] = $this->company('Globex');
        CurrentOrganisation::run($team2->id, function () {
            Location::query()->create(['code' => 'ZZ', 'name' => 'Zulu depot', 'depth' => 0]);
            CostCentre::query()->create(['code' => 'ZCC', 'name' => 'Zulu centre']);
            Custodian::query()->create(['name' => 'Zulu Person']);
        });

        $this->assertSame([], $this->find('zulu'));
    }
}
