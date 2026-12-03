<?php

namespace Tests\Feature\Support;

use App\Enums\Role;
use App\Models\RegisterDocument;
use App\Models\RoleAssignment;
use App\Models\SlaPolicy;
use App\Models\SupportCalendar;
use App\Models\SupportCall;
use App\Models\SupportHoliday;
use App\Models\User;
use App\Services\Support\SupportCalls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/** Who can open what, through the real routes. */
class SupportHttpTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    private function body(array $over = []): array
    {
        return array_merge(['kind' => 'incident', 'category' => 'hardware', 'title' => 'Printer jam', 'description' => 'It is jammed.', 'impact' => 2, 'urgency' => 2], $over);
    }

    public function test_a_requester_logs_a_call_and_sees_only_their_own(): void
    {
        $this->actingAs($this->requester)->post(route('support.store'), $this->body())->assertRedirect();
        $mine = $this->inOrg(fn () => SupportCall::query()->firstOrFail());
        $this->logCall($this->other, ['title' => 'Somebody else’s call']);

        $this->actingAs($this->requester)->get(route('support.index'))->assertOk()->assertSee('Printer jam')->assertDontSee('Somebody else’s call');
        $this->actingAs($this->requester)->get(route('support.show', $mine))->assertOk()->assertSee($mine->reference);
        $theirs = $this->inOrg(fn () => SupportCall::query()->where('requester_id', $this->other->id)->firstOrFail());
        $this->actingAs($this->requester)->get(route('support.show', $theirs))->assertForbidden();
    }

    public function test_the_requester_never_sees_internal_notes_or_the_service_level_detail(): void
    {
        $call = $this->logCall();
        $this->inOrg(fn () => app(SupportCalls::class)->comment($call, $this->desk, 'Secret: the roller is cooked.', true));
        $this->inOrg(fn () => app(SupportCalls::class)->comment($call, $this->desk, 'We are looking at it.'));

        $this->actingAs($this->requester)->get(route('support.show', $call))->assertOk()->assertSee('We are looking at it.')->assertDontSee('Secret: the roller is cooked.')->assertDontSee('Internal note')->assertDontSee('Service level');
        $this->actingAs($this->desk)->get(route('support.show', $call))->assertOk()->assertSee('Secret: the roller is cooked.')->assertSee('Service level');
        $this->actingAs($this->auditor)->get(route('support.show', $call))->assertOk()->assertSee('Secret: the roller is cooked.');
    }

    public function test_a_person_with_no_role_cannot_open_the_support_area(): void
    {
        $norole = User::factory()->withPersonalTeam()->create(['email_verified_at' => now()]);
        $this->team->users()->attach($norole, ['role' => 'editor']);
        $norole->switchTeam($this->team);

        $this->actingAs($norole->fresh())->get(route('support.index'))->assertForbidden();
        $this->actingAs($norole->fresh())->post(route('support.store'), $this->body())->assertForbidden();
    }

    public function test_the_auditor_reads_everything_and_changes_nothing(): void
    {
        $call = $this->logCall();

        $this->actingAs($this->auditor)->get(route('support.index'))->assertOk()->assertSee($call->reference);
        $this->actingAs($this->auditor)->get(route('support.monitor'))->assertOk();
        $this->actingAs($this->auditor)->get(route('support.export'))->assertOk();
        $this->actingAs($this->auditor)->get(route('support.create'))->assertForbidden();
        $this->actingAs($this->auditor)->post(route('support.comment', $call), ['body' => 'hello'])->assertForbidden();
        $this->actingAs($this->auditor)->post(route('support.start', $call))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('support.settings'))->assertForbidden();
    }

    public function test_the_requester_cannot_work_assign_escalate_or_see_the_queue_tools(): void
    {
        $call = $this->logCall();

        foreach (['support.start', 'support.resume', 'support.resolve', 'support.assign', 'support.escalate', 'support.priority', 'support.note', 'support.wait'] as $route) {
            $this->actingAs($this->requester)->post(route($route, $call), ['x' => 1])->assertForbidden();
        }

        $this->actingAs($this->requester)->get(route('support.monitor'))->assertForbidden();
        $this->actingAs($this->requester)->get(route('incidents.index'))->assertForbidden();
        $this->actingAs($this->requester)->get(route('support.export'))->assertForbidden();
    }

    public function test_the_full_story_over_http(): void
    {
        $call = $this->logCall();

        $this->actingAs($this->desk)->post(route('support.start', $call))->assertRedirect(route('support.show', $call));
        $this->actingAs($this->desk)->post(route('support.escalate', $call), ['reason' => 'Needs a technician.'])->assertRedirect();
        $this->assertSame(2, $call->fresh()->line);

        $this->actingAs($this->desk)->post(route('support.start', $call))->assertForbidden();
        $this->actingAs($this->consultant)->post(route('support.start', $call))->assertRedirect();
        $this->actingAs($this->consultant)->post(route('support.resolve', $call), ['resolution' => 'Replaced the roller.'])->assertRedirect();
        $this->actingAs($this->requester)->get(route('support.show', $call))->assertSee('Is it fixed?');
        $this->actingAs($this->requester)->post(route('support.confirm', $call))->assertRedirect();

        $this->assertSame('closed', $call->fresh()->status->value);
        $this->assertSame($call->reference, $call->fresh()->reference);
    }

    public function test_only_the_requester_can_confirm_and_only_while_it_is_resolved(): void
    {
        $call = $this->logCall();
        $this->actingAs($this->requester)->post(route('support.confirm', $call))->assertForbidden();

        $this->actingAs($this->desk)->post(route('support.start', $call));
        $this->actingAs($this->desk)->post(route('support.resolve', $call), ['resolution' => 'Done.']);

        $this->actingAs($this->desk)->post(route('support.confirm', $call))->assertForbidden();
        $this->actingAs($this->other)->post(route('support.confirm', $call))->assertForbidden();
        $this->actingAs($this->requester)->post(route('support.confirm', $call))->assertRedirect();
    }

    public function test_a_call_of_another_organisation_does_not_exist(): void
    {
        [$otherTeam, $otherOwner] = $this->company('Rival Ltd');
        $this->inOrg(fn () => RoleAssignment::query()->create(['user_id' => $otherOwner->id, 'role' => Role::SystemAdministrator]), $otherTeam);
        $theirs = $this->inOrg(fn () => app(SupportCalls::class)->create($otherOwner, ['kind' => 'incident', 'category' => 'other', 'title' => 'Rival call', 'description' => 'Theirs.', 'impact' => 3, 'urgency' => 3]), $otherTeam);

        $this->actingAs($this->admin)->get(route('support.show', $theirs->id))->assertNotFound();
        $this->actingAs($this->admin)->post(route('support.start', $theirs->id))->assertNotFound();
        $this->actingAs($this->admin)->get(route('support.index'))->assertOk()->assertDontSee('Rival call');
    }

    public function test_the_export_defuses_spreadsheet_formulas(): void
    {
        $this->logCall(null, ['title' => '=HYPERLINK("http://evil","click")']);

        $csv = $this->actingAs($this->desk)->get(route('support.export'))->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_the_list_filters_and_a_filter_never_widens_what_a_requester_sees(): void
    {
        $this->logCall($this->requester, ['title' => 'Mine one']);
        $this->logCall($this->other, ['title' => 'Theirs one']);

        $this->actingAs($this->requester)->get(route('support.index', ['q' => 'one', 'scope' => 'all']))->assertSee('Mine one')->assertDontSee('Theirs one');
        $this->actingAs($this->desk)->get(route('support.index', ['q' => 'one']))->assertSee('Mine one')->assertSee('Theirs one');
        $this->actingAs($this->desk)->get(route('support.index', ['unassigned' => 1, 'priority' => 'medium']))->assertOk();
        $this->actingAs($this->desk)->get(route('support.index', ['scope' => 'nonsense', 'line' => '9', 'kind' => 'x']))->assertOk();
    }

    public function test_a_document_is_only_given_to_people_who_can_see_the_call(): void
    {
        $call = $this->logCall();
        $pdf = tempnam(sys_get_temp_dir(), 'sp').'.pdf';
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->actingAs($this->requester)->post(route('support.attach', $call), ['document' => new UploadedFile($pdf, 'a.pdf', 'application/pdf', null, true)])->assertRedirect();
        @unlink($pdf);
        $doc = $this->inOrg(fn () => RegisterDocument::query()->where('subject_type', 'support_call')->firstOrFail());

        $this->actingAs($this->requester)->get(route('support.documents.show', $doc))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->other)->get(route('support.documents.show', $doc))->assertForbidden();
    }

    public function test_the_settings_page_is_for_the_administrator_only_and_saves_hours_and_targets(): void
    {
        $this->actingAs($this->desk)->get(route('support.settings'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('support.settings'))->assertOk()->assertSee('Needs checking');

        $this->actingAs($this->admin)->put(route('support.settings.hours'), ['days' => [1, 2, 3, 4, 5], 'opens' => '09:00', 'closes' => '17:00', 'timezone' => 'Africa/Johannesburg'])->assertRedirect();
        $this->assertSame('09:00', $this->inOrg(fn () => SupportCalendar::query()->firstOrFail())->opens);

        $this->actingAs($this->admin)->put(route('support.settings.hours'), ['days' => [1], 'opens' => '17:00', 'closes' => '09:00', 'timezone' => 'Africa/Johannesburg'])->assertSessionHasErrors('closes');

        $policy = $this->inOrg(fn () => SlaPolicy::query()->where('is_default', true)->firstOrFail());
        $targets = ['response' => ['critical' => 30, 'high' => 60, 'medium' => 90, 'low' => 120], 'resolution' => ['critical' => 60, 'high' => 120, 'medium' => 240, 'low' => 480]];
        $this->actingAs($this->admin)->put(route('support.settings.policies.update', $policy), $targets + ['achievement_percent' => 95, 'warning_percent' => 70])->assertRedirect();
        $this->assertSame(95, $policy->fresh()->achievement_percent);

        $bad = $targets;
        $bad['resolution']['critical'] = 10;
        $this->actingAs($this->admin)->put(route('support.settings.policies.update', $policy), $bad + ['achievement_percent' => 95, 'warning_percent' => 70])->assertSessionHasErrors('resolution.critical');

        $holiday = $this->inOrg(fn () => SupportHoliday::query()->firstOrFail());
        $this->actingAs($this->admin)->post(route('support.settings.holidays.confirm', $holiday))->assertRedirect();
        $this->assertTrue($holiday->fresh()->confirmed);
        $this->actingAs($this->admin)->post(route('support.settings.holidays.store'), ['on_date' => '2026-12-18', 'name' => 'Year-end closure'])->assertRedirect();
        $this->actingAs($this->admin)->delete(route('support.settings.holidays.destroy', $holiday))->assertRedirect();
    }

    public function test_the_monitor_shows_real_counts(): void
    {
        $this->logCall();
        $this->logCall();

        $this->actingAs($this->desk)->get(route('support.monitor'))->assertOk()->assertSee('Open calls')->assertSee('Nothing was resolved in this period');
    }
}
