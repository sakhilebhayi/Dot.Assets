<?php

namespace Tests\Feature\Reports;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\Department;
use App\Models\ReportSchedule;
use App\Models\SavedReport;
use App\Models\Team;
use App\Models\User;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

class ReportPagesTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    private Team $team;

    private User $admin;

    private User $deptManager;

    private User $readOnly;

    /** @var array<string, mixed> */
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->team, $owner] = $this->company();
        $this->a = $this->structure($this->team);
        $this->admin = $this->member($this->team, Role::SystemAdministrator);
        $second = CurrentOrganisation::run($this->team->id, fn () => Department::query()->create(['code' => 'OPS', 'name' => 'Operations']));
        $this->deptManager = $this->member($this->team, Role::DepartmentManager, $this->a['department']->id);
        $this->readOnly = $this->member($this->team, Role::ReadOnly);

        CurrentOrganisation::run($this->team->id, function () use ($owner, $second) {
            Asset::query()->forceCreate(['asset_number' => 'A-1', 'description' => 'Laptop', 'department_id' => $this->a['department']->id, 'acquisition_cost_cents' => 1000000, 'created_by' => $owner->id]);
            Asset::query()->forceCreate(['asset_number' => 'A-2', 'description' => '=HYPERLINK("http://evil.test","x")', 'department_id' => $this->a['department']->id, 'acquisition_cost_cents' => 250000, 'created_by' => $owner->id]);
            Asset::query()->forceCreate(['asset_number' => 'B-1', 'description' => 'Forklift', 'department_id' => $second->id, 'acquisition_cost_cents' => 9000000, 'created_by' => $owner->id]);
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    public function test_the_catalogue_lists_only_the_reports_a_role_may_run(): void
    {
        $this->actingAs($this->admin)->get(route('reports.index'))->assertOk()->assertSee('Asset register')->assertSee('Audit trail')->assertSee('Support calls and service levels');

        $this->actingAs($this->deptManager)->get(route('reports.index'))->assertOk()->assertSee('Asset register')->assertSee('Movements')->assertDontSee('Audit trail')->assertDontSee('Support calls and service levels');
    }

    public function test_a_report_a_role_may_not_run_is_a_403_like_every_other_door_and_an_unknown_one_is_a_404(): void
    {
        $this->actingAs($this->deptManager)->get(route('reports.show', 'audit'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reports.show', 'nonsense'))->assertNotFound();
        $this->actingAs($this->admin)->get('/reports/assets;drop')->assertNotFound();
    }

    public function test_the_report_page_shows_rows_totals_and_the_builder(): void
    {
        $this->actingAs($this->admin)->get(route('reports.show', ['report' => 'assets', 'columns' => ['asset_number', 'acquisition_cost']]))
            ->assertOk()->assertSee('A-1')->assertSee('B-1')->assertSee('3 rows')->assertSee('R 102 500.00')->assertSee('Run report')->assertSee('Columns (2 of 20)');
    }

    public function test_a_bad_choice_shows_a_message_and_the_default_report_never_an_error(): void
    {
        $this->actingAs($this->admin)->get(route('reports.show', ['report' => 'assets', 'columns' => ['asset_number; drop table assets']]))
            ->assertOk()->assertSee('That choice could not be used')->assertSee('A-1');

        $this->actingAs($this->admin)->get(route('reports.show', ['report' => 'assets', 'filters' => ['nonsense' => 'x']]))->assertOk()->assertSee('That choice could not be used');
        $this->assertSame(3, DB::table('assets')->count());
    }

    public function test_a_department_role_sees_only_its_departments_rows_on_every_surface(): void
    {
        $show = $this->actingAs($this->deptManager)->get(route('reports.show', 'assets'))->assertOk();
        $show->assertSee('A-1')->assertDontSee('B-1')->assertSee('2 rows');

        $this->actingAs($this->deptManager)->get(route('reports.print', 'assets'))->assertOk()->assertSee('A-1')->assertDontSee('B-1');
        $csv = $this->actingAs($this->deptManager)->get(route('reports.export', ['report' => 'assets', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('A-1', $csv);
        $this->assertStringNotContainsString('B-1', $csv);

        $grouped = $this->actingAs($this->deptManager)->get(route('reports.show', ['report' => 'assets', 'group' => 'department']))->assertOk()->getContent();
        $section = substr($grouped, (int) strpos($grouped, 'id="rp-groups"'));
        $section = substr($section, 0, (int) strpos($section, '</section>'));
        $this->assertStringContainsString('Finance', $section);
        $this->assertStringNotContainsString('Operations', $section, 'a grouped report never lists the other department');
    }

    public function test_the_csv_export_defuses_formulas_and_is_written_to_the_audit_trail(): void
    {
        $csv = $this->actingAs($this->admin)->get(route('reports.export', ['report' => 'assets', 'format' => 'csv', 'columns' => ['asset_number', 'description']]))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);

        $entry = DB::table('audit_entries')->where('action', 'report.exported')->first();
        $this->assertNotNull($entry);
        $this->assertSame($this->admin->id, (int) $entry->actor_id);
        $after = json_decode((string) $entry->after, true);
        $this->assertSame('assets', $after['report']);
        $this->assertSame(3, $after['rows']);
        $this->assertSame('csv', $after['format']);
    }

    public function test_the_excel_export_is_a_workbook_with_no_formulas(): void
    {
        $response = $this->actingAs($this->admin)->get(route('reports.export', ['report' => 'assets', 'format' => 'xlsx', 'columns' => ['asset_number', 'description']]))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $this->assertStringContainsString('A-1', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('&apos;=HYPERLINK', $sheet);
    }

    public function test_exporting_needs_the_export_right_and_a_valid_choice(): void
    {
        $this->actingAs($this->readOnly)->get(route('reports.export', ['report' => 'assets']))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reports.export', ['report' => 'assets', 'columns' => ['password']]))->assertStatus(422);
        $this->assertSame(0, DB::table('audit_entries')->where('action', 'report.exported')->count());
    }

    public function test_a_read_only_person_may_open_a_report_but_not_save_one(): void
    {
        $this->actingAs($this->readOnly)->get(route('reports.show', 'assets'))->assertOk()->assertDontSee('Keep this report')->assertDontSee('format=xlsx', false);
        $this->actingAs($this->readOnly)->post(route('reports.save', 'assets'), ['name' => 'Mine'])->assertForbidden();
    }

    public function test_saving_sharing_scheduling_and_removing_a_report(): void
    {
        $this->actingAs($this->admin)->post(route('reports.save', 'assets'), ['name' => 'Cheap assets', 'columns' => ['asset_number', 'acquisition_cost'], 'filters' => ['q' => 'A-'], 'sort' => 'acquisition_cost', 'direction' => 'desc'])
            ->assertRedirect();

        $saved = SavedReport::query()->firstOrFail();
        $this->assertSame('assets', $saved->report_key);
        $this->assertSame(['columns' => ['asset_number', 'acquisition_cost'], 'filters' => ['q' => 'A-'], 'sort' => 'acquisition_cost', 'direction' => 'desc', 'group' => null], $saved->spec);

        $this->actingAs($this->admin)->get(route('reports.saved', $saved))->assertRedirect();
        $this->actingAs($this->admin)->post(route('reports.save', 'assets'), ['name' => 'Cheap assets'])->assertSessionHasErrors('name');

        // Private to its owner until shared.
        $this->actingAs($this->deptManager)->get(route('reports.saved', $saved))->assertForbidden();
        $this->actingAs($this->admin)->post(route('reports.share', $saved))->assertRedirect();
        $this->actingAs($this->deptManager)->get(route('reports.saved', $saved))->assertRedirect();
        $this->actingAs($this->deptManager)->post(route('reports.share', $saved))->assertForbidden();
        $this->actingAs($this->deptManager)->delete(route('reports.forget', $saved))->assertForbidden();

        $this->actingAs($this->admin)->post(route('reports.schedule', $saved), ['frequency' => 'weekly', 'format' => 'xlsx'])->assertRedirect();
        $this->assertSame(1, ReportSchedule::query()->count());
        $this->actingAs($this->admin)->post(route('reports.schedule', $saved), ['frequency' => 'yearly', 'format' => 'xlsx'])->assertSessionHasErrors('frequency');
        $this->actingAs($this->admin)->get(route('reports.index'))->assertSee('Sent to you only')->assertSee('Cheap assets');

        $this->actingAs($this->admin)->delete(route('reports.forget', $saved))->assertRedirect(route('reports.index'));
        $this->assertSame(0, SavedReport::query()->count());
        $this->assertSame(0, ReportSchedule::query()->count());
        $this->assertSame(['report.saved', 'report.shared', 'report.scheduled', 'report.deleted'], DB::table('audit_entries')->whereIn('action', ['report.saved', 'report.shared', 'report.scheduled', 'report.deleted'])->orderBy('id')->pluck('action')->all());
    }

    public function test_a_saved_report_from_another_organisation_is_a_404(): void
    {
        [$other, $otherOwner] = $this->company('Other Ltd');
        $outsider = $this->member($other, Role::SystemAdministrator);
        $saved = CurrentOrganisation::run($other->id, fn () => SavedReport::query()->create(['user_id' => $outsider->id, 'name' => 'Theirs', 'report_key' => 'assets', 'spec' => [], 'shared' => true]));

        $this->actingAs($this->admin)->get(route('reports.saved', $saved->id))->assertNotFound();
        $this->actingAs($this->admin)->delete(route('reports.forget', $saved->id))->assertNotFound();
    }

    public function test_dashboards_show_only_what_the_person_may_run_and_open_as_reports(): void
    {
        $this->actingAs($this->admin)->get(route('dashboards.index'))->assertOk()->assertSee('Asset manager')->assertSee('Support');
        $this->actingAs($this->deptManager)->get(route('dashboards.index'))->assertOk()->assertSee('Asset manager')->assertDontSee(route('dashboards.show', 'support'), false)->assertDontSee(route('dashboards.show', 'verification'), false);

        $page = $this->actingAs($this->admin)->get(route('dashboards.show', 'asset-manager'))->assertOk()->assertSee('Assets by department')->assertSee('Show these figures as a table');
        $page->assertSee('Finance')->assertSee('Operations')->assertSee('Open as a report: Asset register');

        $mine = $this->actingAs($this->deptManager)->get(route('dashboards.show', 'asset-manager'))->assertOk();
        $mine->assertSee('Finance')->assertDontSee('Operations');

        $this->actingAs($this->deptManager)->get(route('dashboards.show', 'support'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('dashboards.show', 'nonsense'))->assertNotFound();
    }

    public function test_a_chart_and_its_table_hold_the_same_figures(): void
    {
        $html = $this->actingAs($this->admin)->get(route('dashboards.show', 'finance'))->assertOk()->getContent();

        $this->assertStringContainsString('<svg class="chart__bar"', $html);
        $this->assertStringNotContainsString('style="', substr($html, strpos($html, 'chart__rows') ?: 0, 4000), 'the bars are sized by attributes, so the nonce policy needs no inline style');
        preg_match_all('/<span class="chart__value">([^<]*)<\/span>/', $html, $bars);
        preg_match_all('/<td class="is-num rg-code">([^<]*)<\/td>/', $html, $cells);

        $this->assertNotEmpty($bars[1]);
        foreach ($bars[1] as $shown) {
            $this->assertContains($shown, $cells[1], 'every figure on a bar is also in the table: '.$shown);
        }
    }

    public function test_the_print_view_is_plain_and_says_who_printed_it(): void
    {
        $this->actingAs($this->admin)->get(route('reports.print', ['report' => 'assets', 'filters' => ['q' => 'A-']]))->assertOk()->assertSee('Printed')->assertSee('A-1')->assertDontSee('B-1');
    }
}
