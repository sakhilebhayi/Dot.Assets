<?php

namespace Tests\Feature\Reports;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\Department;
use App\Models\Team;
use App\Models\User;
use App\Services\Reports\InvalidReportSpec;
use App\Services\Reports\ReportCatalogue;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportSpec;
use App\Services\Reports\XlsxWriter;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRegister;
use Tests\TestCase;

/** The report engine: only whitelisted keys become SQL, every row is the organisation's and inside the person's scope, and exports stay flat in memory. */
class ReportEngineTest extends TestCase
{
    use BuildsRegister;
    use RefreshDatabase;

    private Team $team;

    private User $admin;

    private User $deptManager;

    /** @var array<string, mixed> */
    private array $a;

    private Department $second;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->team, $owner] = $this->company();
        $this->a = $this->structure($this->team);
        $this->admin = $this->member($this->team, Role::SystemAdministrator);
        $this->second = CurrentOrganisation::run($this->team->id, fn () => Department::query()->create(['code' => 'OPS', 'name' => 'Operations']));
        $this->deptManager = $this->member($this->team, Role::DepartmentManager, $this->a['department']->id);

        CurrentOrganisation::run($this->team->id, function () use ($owner) {
            Asset::query()->forceCreate(['asset_number' => 'A-1', 'description' => 'Laptop', 'department_id' => $this->a['department']->id, 'acquisition_cost_cents' => 1000000, 'created_by' => $owner->id]);
            Asset::query()->forceCreate(['asset_number' => 'A-2', 'description' => '=HYPERLINK("http://evil.test","x")', 'department_id' => $this->a['department']->id, 'acquisition_cost_cents' => 250000, 'created_by' => $owner->id]);
            Asset::query()->forceCreate(['asset_number' => 'B-1', 'description' => 'Forklift', 'department_id' => $this->second->id, 'acquisition_cost_cents' => 9000000, 'created_by' => $owner->id]);
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownRegister();
        parent::tearDown();
    }

    private function report(User $user, string $report, array $input = []): array
    {
        return CurrentOrganisation::run($this->team->id, function () use ($user, $report, $input) {
            $definition = app(ReportCatalogue::class)->find($report);
            $spec = ReportSpec::fromInput($definition, $input);

            return app(ReportRunner::class)->page($definition, $spec, $user, 1);
        });
    }

    public function test_only_keys_the_report_defines_are_accepted(): void
    {
        $definition = app(ReportCatalogue::class)->find('assets');

        foreach ([
            ['columns' => ['asset_number; drop table assets']],
            ['columns' => ['asset_number', 'password']],
            ['sort' => 'a.id desc, (select 1)'],
            ['group' => 'description'],
            ['filters' => ['nonsense' => 'x']],
            ['filters' => ['status' => 'not-a-status']],
            ['filters' => ['acquired_from' => 'yesterday']],
            ['filters' => ['archived' => 'maybe']],
            ['filters' => 'a=1'],
        ] as $input) {
            try {
                ReportSpec::fromInput($definition, $input);
                $this->fail('accepted '.json_encode($input));
            } catch (InvalidReportSpec $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_a_value_is_bound_never_placed_in_the_sql(): void
    {
        $result = $this->report($this->admin, 'assets', ['filters' => ['q' => "x' or '1'='1"]]);

        $this->assertSame(0, $result['total']);
        $this->assertSame(3, DB::table('assets')->count());

        $result = $this->report($this->admin, 'assets', ['filters' => ['q' => "'; drop table assets; --"]]);
        $this->assertSame(0, $result['total']);
        $this->assertSame(3, DB::table('assets')->count());
    }

    public function test_a_person_confined_to_a_department_sees_only_its_assets(): void
    {
        $all = $this->report($this->admin, 'assets');
        $mine = $this->report($this->deptManager, 'assets');

        $this->assertSame(3, $all['total']);
        $this->assertSame(2, $mine['total']);
        $this->assertNotContains('B-1', array_column($mine['rows'], 0));

        $grouped = CurrentOrganisation::run($this->team->id, function () {
            $definition = app(ReportCatalogue::class)->find('assets');

            return app(ReportRunner::class)->grouped($definition, ReportSpec::fromInput($definition, ['group' => 'department', 'columns' => ['department', 'acquisition_cost']]), $this->deptManager);
        });

        $this->assertSame(['Finance'], array_column($grouped['rows'], 'label'), 'a grouped report never leaks the other department either');
    }

    public function test_data_that_is_not_about_an_asset_is_closed_to_a_department_role(): void
    {
        $runner = app(ReportRunner::class);
        $catalogue = app(ReportCatalogue::class);

        CurrentOrganisation::run($this->team->id, function () use ($runner, $catalogue) {
            $this->assertFalse($runner->canRun($this->deptManager, $catalogue->find('support')));
            $this->assertFalse($runner->canRun($this->deptManager, $catalogue->find('audit')));
            $this->assertTrue($runner->canRun($this->admin, $catalogue->find('audit')));
        });
    }

    public function test_one_organisation_never_reads_anothers_rows(): void
    {
        [$other, $otherOwner] = $this->company('Other Ltd');
        CurrentOrganisation::run($other->id, fn () => Asset::query()->forceCreate(['asset_number' => 'Z-9', 'description' => 'Secret', 'created_by' => $otherOwner->id]));

        $result = $this->report($this->admin, 'assets');
        $this->assertSame(3, $result['total']);
        $this->assertNotContains('Z-9', array_column($result['rows'], 0));

        $mine = CurrentOrganisation::run($other->id, function () use ($otherOwner) {
            $admin = $this->member(Team::query()->findOrFail(CurrentOrganisation::id()), Role::SystemAdministrator);
            $definition = app(ReportCatalogue::class)->find('assets');

            return app(ReportRunner::class)->page($definition, ReportSpec::fromInput($definition, []), $admin, 1);
        });

        $this->assertSame(1, $mine['total']);
    }

    public function test_totals_add_up_over_every_row_the_filters_leave(): void
    {
        $totals = CurrentOrganisation::run($this->team->id, function () {
            $definition = app(ReportCatalogue::class)->find('assets');
            $spec = ReportSpec::fromInput($definition, ['columns' => ['asset_number', 'acquisition_cost'], 'filters' => ['department' => (string) $this->a['department']->id]]);

            return app(ReportRunner::class)->totals($definition, $spec, $this->admin);
        });

        $this->assertSame(2, $totals['count']);
        $this->assertSame('R 12 500.00', $totals['sums']['acquisition_cost']);
    }

    public function test_every_report_in_the_catalogue_runs_on_an_empty_organisation(): void
    {
        [$empty, $owner] = $this->company('Empty Ltd');

        CurrentOrganisation::run($empty->id, function () use ($empty) {
            $admin = $this->member($empty, Role::SystemAdministrator);

            foreach (app(ReportCatalogue::class)->all() as $key => $definition) {
                $spec = ReportSpec::fromInput($definition, []);
                $page = app(ReportRunner::class)->page($definition, $spec, $admin, 1);
                $this->assertSame(0, $page['total'], $key);

                foreach ($definition->columns() as $column) {
                    if ($column->groupable) {
                        $grouped = ReportSpec::fromInput($definition, ['group' => $column->key, 'columns' => [$column->key]]);
                        app(ReportRunner::class)->grouped($definition, $grouped, $admin);
                    }
                }

                app(ReportRunner::class)->totals($definition, $spec, $admin);
            }
        });
    }

    public function test_the_xlsx_writer_writes_text_only_never_a_formula(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $count = XlsxWriter::write($path, 'Bad/Name:[x]', ['Description'], [['=HYPERLINK("http://evil.test")'], ['@SUM(1)'], ["tab\x01ctl <b>&"], [12.5]]);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();
        @unlink($path);

        $this->assertSame(4, $count);
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('&apos;=HYPERLINK', $sheet);
        $this->assertStringContainsString('&apos;@SUM', $sheet);
        $this->assertStringNotContainsString("\x01", $sheet);
        $this->assertStringContainsString('&lt;b&gt;&amp;', $sheet);
        $this->assertStringContainsString('<v>12.5</v>', $sheet);
        $this->assertStringNotContainsString('[', $workbook);
        $this->assertStringNotContainsString('/', substr($workbook, strpos($workbook, '<sheet ') ?: 0, 40));
    }

    public function test_fifty_thousand_rows_stream_in_flat_memory(): void
    {
        $now = now()->toDateTimeString();

        foreach (array_chunk(range(1, 50000), 1000) as $chunk) {
            DB::table('assets')->insert(array_map(fn ($i) => [
                'organisation_id' => $this->team->id, 'asset_number' => 'BULK-'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'description' => 'Bulk asset '.$i,
                'acquisition_cost_cents' => 100, 'department_id' => $this->a['department']->id, 'created_by' => $this->admin->id, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        gc_collect_cycles();
        $before = memory_get_usage();
        $rows = 0;

        CurrentOrganisation::run($this->team->id, function () use (&$rows) {
            $definition = app(ReportCatalogue::class)->find('assets');
            $spec = ReportSpec::fromInput($definition, ['columns' => ['asset_number', 'description', 'department', 'acquisition_cost']]);

            foreach (app(ReportRunner::class)->stream($definition, $spec, $this->admin, 100000) as $row) {
                $rows++;
            }
        });

        $this->assertSame(50003, $rows);
        $this->assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $before, 'the rows are never held together');
    }
}
