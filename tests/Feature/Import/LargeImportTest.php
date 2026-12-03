<?php

namespace Tests\Feature\Import;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Models\Asset;
use App\Models\ImportIssue;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** Size: a 50,000-row file is read as a stream (memory stays flat), the report is capped but its counts stay exact, and the limits refuse what is too big. */
class LargeImportTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImports();
    }

    protected function tearDown(): void
    {
        $this->tearDownImports();
        parent::tearDown();
    }

    private function bigCsv(int $rows, bool $broken = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'big').'.csv';
        $h = fopen($path, 'w');
        fputcsv($h, ['Asset number', 'Description', 'Serial number', 'Department', 'Acquisition date', 'Acquisition cost'], ',', '"', '');

        for ($i = 1; $i <= $rows; $i++) {
            fputcsv($h, ['BIG-'.str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'Asset number '.$i, 'SER'.$i, 'FIN', '15/03/2024', $broken ? 'lots' : (string) (100 + $i % 900)], ',', '"', '');
        }

        fclose($h);

        return $path;
    }

    /** @return array<string, string> */
    private function mapping(): array
    {
        return ['asset_number' => 'Asset number', 'description' => 'Description', 'serial_number' => 'Serial number', 'department' => 'Department', 'acquisition_date' => 'Acquisition date', 'acquisition_cost' => 'Acquisition cost'];
    }

    public function test_fifty_thousand_rows_are_checked_with_memory_that_stays_bounded(): void
    {
        $path = $this->bigCsv(50000);
        $file = new UploadedFile($path, 'big.csv', 'text/csv', null, true);

        gc_collect_cycles();
        $before = memory_get_usage(true);
        $batch = $this->checked($file, ImportKind::AssetRegister, $this->mapping());
        $grew = (memory_get_peak_usage(true) - $before) / 1048576;

        $this->assertSame(ImportStatus::Validated, $batch->status);
        $this->assertSame([50000, 50000, 0, 50000], [$batch->total_rows, $batch->valid_rows, $batch->error_rows, $batch->create_count]);
        $this->assertLessThan(120, $grew, 'peak memory grew by '.round($grew).' MB for 50,000 rows');
        @unlink($path);
    }

    public function test_the_report_keeps_a_capped_list_but_the_counts_stay_exact(): void
    {
        config(['assets.import.issues_stored_max' => 50]);
        $path = $this->bigCsv(400, true);

        $batch = $this->checked(new UploadedFile($path, 'broken.csv', 'text/csv', null, true), ImportKind::AssetRegister, $this->mapping());

        $this->assertSame(400, $batch->error_rows);
        $this->assertSame(400, $batch->issue_count);
        $this->assertSame(50, ImportIssue::query()->where('batch_id', $batch->id)->count());
        @unlink($path);
    }

    public function test_a_few_thousand_rows_are_imported_whole_with_a_trail_per_asset(): void
    {
        $path = $this->bigCsv(3000);

        $batch = $this->imported(new UploadedFile($path, 'three-thousand.csv', 'text/csv', null, true), ImportKind::AssetRegister, $this->mapping());

        $this->assertSame(ImportStatus::Applied, $batch->status);
        $this->assertSame(3000, CurrentOrganisation::run($this->team->id, fn () => Asset::query()->count()));
        $this->assertSame(3000, DB::table('audit_entries')->where('action', 'asset.imported')->count());
        $this->assertTrue(app(AuditLog::class)->verify($this->team->id)['ok']);
        $this->assertSame(3000, DB::table('import_effects')->where('batch_id', $batch->id)->count());
        @unlink($path);
    }

    public function test_a_file_with_too_many_rows_is_refused_and_nothing_is_written(): void
    {
        config(['assets.import.max_rows' => 100]);
        $path = $this->bigCsv(150);

        $batch = $this->checked(new UploadedFile($path, 'too-long.csv', 'text/csv', null, true), ImportKind::AssetRegister, $this->mapping());

        $this->assertSame(ImportStatus::Failed, $batch->status);
        $this->assertStringContainsString('more than 100 rows', (string) $batch->message);
        $this->assertSame(0, CurrentOrganisation::run($this->team->id, fn () => Asset::query()->count()));
        @unlink($path);
    }

    public function test_a_file_over_the_size_limit_is_refused_at_upload(): void
    {
        config(['assets.import.max_bytes' => 1000]);
        $path = $this->bigCsv(200);

        $this->actingAs($this->uploader)->post('/imports', ['kind' => 'asset_register', 'file' => new UploadedFile($path, 'huge.csv', 'text/csv', null, true)])->assertSessionHasErrors('file');
        @unlink($path);
    }
}
