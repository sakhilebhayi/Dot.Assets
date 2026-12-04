<?php

namespace Tests\Feature\Operations;

use App\Models\AuditEntry;
use App\Models\StorageQuota;
use App\Notifications\SupportNotice;
use App\Services\Operations\Retention;
use App\Services\Operations\StorageUsage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

class StorageRetentionTest extends TestCase
{
    use BuildsSupport;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupport();
        Storage::fake('local');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownSupport();
        parent::tearDown();
    }

    /** An import batch with a real file behind it. */
    private function batch(int $org, string $status, int $bytes, ?string $name = null, string $updated = 'now'): string
    {
        $path = 'imports/'.$org.'/'.($name ?? uniqid()).'.csv';
        Storage::disk('local')->put($path, str_repeat('x', $bytes));
        DB::table('import_batches')->insert([
            'organisation_id' => $org, 'kind' => 'asset_register', 'status' => $status, 'original_name' => 'a.csv', 'stored_path' => $path, 'file_hash' => hash('sha256', $path), 'size_bytes' => $bytes,
            'format' => 'csv', 'uploaded_by' => $this->admin->id, 'created_at' => $updated === 'now' ? now() : CarbonImmutable::parse($updated), 'updated_at' => $updated === 'now' ? now() : CarbonImmutable::parse($updated),
        ]);

        return $path;
    }

    public function test_usage_is_counted_from_the_records_and_one_organisation_never_sees_another(): void
    {
        [$other] = $this->company('Globex');
        $this->batch($this->team->id, 'applied', 1000);
        $this->batch($this->team->id, 'uploaded', 500);
        $this->batch($other->id, 'applied', 9999);
        $usage = app(StorageUsage::class);

        $this->assertSame(1500, $usage->total($this->team->id));
        $this->assertSame(['bytes' => 1500, 'files' => 2], array_intersect_key($usage->categories($this->team->id)['imports'], ['bytes' => 1, 'files' => 1]));
        $this->assertSame(9999, $usage->total($other->id));
    }

    public function test_the_quota_defaults_from_config_and_warns_at_eighty_and_ninety_five_percent(): void
    {
        $usage = app(StorageUsage::class);
        $this->assertSame((int) config('assets.operations.default_quota_bytes'), $usage->quota($this->team->id));

        $this->inOrg(fn () => StorageQuota::query()->create(['quota_bytes' => 1000]));
        $this->assertNull($usage->warningLevel($this->team->id));

        $this->batch($this->team->id, 'applied', 800);
        $this->assertSame(80, $usage->warningLevel($this->team->id));

        $this->batch($this->team->id, 'applied', 160);
        $this->assertSame(95, $usage->warningLevel($this->team->id));
        $this->assertSame(96.0, $usage->percent($this->team->id));
    }

    public function test_the_storage_check_warns_the_administrators_once_a_week_per_level(): void
    {
        Notification::fake();
        $this->inOrg(fn () => StorageQuota::query()->create(['quota_bytes' => 1000]));
        $this->batch($this->team->id, 'applied', 900);

        $this->artisan('assets:storage-check')->assertSuccessful();
        $this->artisan('assets:storage-check')->assertSuccessful();

        Notification::assertSentToTimes($this->admin, SupportNotice::class, 1);
        Notification::assertSentTo($this->admin, SupportNotice::class, fn (SupportNotice $n) => $n->type === 'storage.warning');
        Notification::assertNotSentTo($this->requester, SupportNotice::class);
    }

    public function test_orphans_are_found_and_the_clean_up_lists_first_and_only_deletes_old_ones_with_apply(): void
    {
        $owned = $this->batch($this->team->id, 'applied', 100);
        Storage::disk('local')->put('documents/'.$this->team->id.'/support_call/9-old.pdf', 'old');
        Storage::disk('local')->put('documents/'.$this->team->id.'/support_call/9-new.pdf', 'new');
        touch(Storage::disk('local')->path('documents/'.$this->team->id.'/support_call/9-old.pdf'), now()->subDays(3)->getTimestamp());
        touch(Storage::disk('local')->path('documents/'.$this->team->id.'/support_call/9-new.pdf'), now()->getTimestamp());

        $orphans = app(StorageUsage::class)->orphans($this->team->id);
        $this->assertSame(['documents/'.$this->team->id.'/support_call/9-new.pdf', 'documents/'.$this->team->id.'/support_call/9-old.pdf'], collect(array_keys($orphans))->sort()->values()->all());

        $this->artisan('assets:storage-clean')->expectsOutputToContain('Nothing was deleted')->assertSuccessful();
        Storage::disk('local')->assertExists('documents/'.$this->team->id.'/support_call/9-old.pdf');

        $this->artisan('assets:storage-clean', ['--apply' => true])->assertSuccessful();
        Storage::disk('local')->assertMissing('documents/'.$this->team->id.'/support_call/9-old.pdf');
        Storage::disk('local')->assertExists('documents/'.$this->team->id.'/support_call/9-new.pdf');
        Storage::disk('local')->assertExists($owned);
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'storage.orphans_deleted')->exists()));
    }

    public function test_every_retention_period_starts_at_zero_and_zero_deletes_nothing(): void
    {
        $path = $this->batch($this->team->id, 'applied', 100, null, '2020-01-01');
        $retention = app(Retention::class);

        foreach (array_keys(Retention::CATEGORIES) as $category) {
            $this->assertSame(0, $retention->days($this->team->id, $category), $category);
        }

        $this->assertSame(array_fill_keys(array_keys(Retention::CATEGORIES), 0), $retention->prune($this->team->id, true));
        $this->artisan('assets:retention-prune')->expectsOutputToContain('nothing is ever deleted')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
    }

    public function test_a_period_removes_only_finished_old_import_files_keeps_the_record_and_is_audited(): void
    {
        $old = $this->batch($this->team->id, 'applied', 100, 'old', '2026-01-01');
        $recent = $this->batch($this->team->id, 'applied', 100, 'recent', now()->subDays(5)->toDateTimeString());
        $waiting = $this->batch($this->team->id, 'awaiting_approval', 100, 'waiting', '2026-01-01');
        [$other] = $this->company('Globex');
        $theirs = $this->batch($other->id, 'applied', 100, 'theirs', '2026-01-01');

        $retention = app(Retention::class);
        $retention->set($this->team->id, 'import_files', 90);

        $counted = $retention->prune($this->team->id, false);
        $this->assertSame(1, $counted['import_files'], 'a dry run counts and deletes nothing');
        Storage::disk('local')->assertExists($old);

        $this->assertSame(1, $retention->prune($this->team->id, true)['import_files']);
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($recent);
        Storage::disk('local')->assertExists($waiting);
        Storage::disk('local')->assertExists($theirs);
        $this->assertSame(3, DB::table('import_batches')->where('organisation_id', $this->team->id)->count(), 'the import and its report stay');
        $this->assertSame('', DB::table('import_batches')->where('stored_path', '')->value('stored_path'));
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'retention.pruned')->exists()));

        // The audit trail has no period: it cannot be named.
        $this->assertArrayNotHasKey('audit', Retention::CATEGORIES);
    }

    public function test_notices_and_the_delivery_log_are_pruned_only_past_their_period(): void
    {
        DB::table('notification_deliveries')->insert([['organisation_id' => $this->team->id, 'type' => 'x', 'channel' => 'mail', 'status' => 'sent', 'created_at' => '2026-01-01 00:00:00'], ['organisation_id' => $this->team->id, 'type' => 'x', 'channel' => 'mail', 'status' => 'sent', 'created_at' => now()]]);
        DB::table('security_events')->insert([['organisation_id' => $this->team->id, 'kind' => 'access_denied', 'created_at' => '2026-01-01 00:00:00'], ['organisation_id' => $this->team->id, 'kind' => 'access_denied', 'created_at' => now()]]);
        $retention = app(Retention::class);
        $retention->set($this->team->id, 'notifications', 30);
        $retention->set($this->team->id, 'security_events', 30);

        $result = $retention->prune($this->team->id, true);

        $this->assertSame(1, $result['notifications']);
        $this->assertSame(1, $result['security_events']);
        $this->assertSame(1, DB::table('notification_deliveries')->count());
        $this->assertSame(1, DB::table('security_events')->count());
    }
}
