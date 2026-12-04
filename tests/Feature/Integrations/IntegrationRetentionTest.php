<?php

namespace Tests\Feature\Integrations;

use App\Models\ApiRequestLog;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Operations\Retention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsSupport;
use Tests\TestCase;

/** The API log and the webhook delivery log follow the same retention rule as everything else: 0 keeps them for ever, a number deletes only what is finished and older. */
class IntegrationRetentionTest extends TestCase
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

    public function test_the_api_log_is_kept_for_ever_until_a_period_is_set_then_only_old_lines_go(): void
    {
        $this->inOrg(function () {
            ApiRequestLog::query()->create(['method' => 'GET', 'path' => '/api/v1/assets', 'status' => 200, 'duration_ms' => 5, 'created_at' => now()->subDays(90)]);
            ApiRequestLog::query()->create(['method' => 'GET', 'path' => '/api/v1/assets', 'status' => 200, 'duration_ms' => 5, 'created_at' => now()->subDays(2)]);
        });
        $retention = app(Retention::class);

        $this->assertSame(0, $retention->prune($this->team->id, true)['api_logs']);
        $this->assertSame(2, $this->inOrg(fn () => ApiRequestLog::query()->count()));

        $retention->set($this->team->id, 'api_logs', 30);
        $this->assertSame(1, $retention->prune($this->team->id, false)['api_logs'], 'A dry run only counts.');
        $this->assertSame(2, $this->inOrg(fn () => ApiRequestLog::query()->count()));

        $retention->prune($this->team->id, true);
        $this->assertSame(1, $this->inOrg(fn () => ApiRequestLog::query()->count()));
    }

    public function test_only_finished_webhook_deliveries_older_than_the_period_are_deleted(): void
    {
        $this->inOrg(function () {
            $endpoint = WebhookEndpoint::query()->create(['name' => 'x', 'url' => 'https://hooks.example.com/x', 'secret' => 's', 'events' => ['asset.created'], 'created_by' => $this->admin->id]);
            $make = fn (string $status, int $days) => WebhookDelivery::query()->create(['endpoint_id' => $endpoint->id, 'event' => 'asset.created', 'event_id' => (string) Str::uuid(), 'payload' => [], 'status' => $status, 'updated_at' => now()->subDays($days)]);

            foreach ([['sent', 90], ['failed', 90], ['cancelled', 90], ['pending', 90], ['sent', 2]] as [$status, $days]) {
                $delivery = $make($status, $days);
                WebhookDelivery::query()->whereKey($delivery->id)->toBase()->update(['updated_at' => now()->subDays($days)]);
            }
        });

        app(Retention::class)->set($this->team->id, 'webhook_deliveries', 30);
        app(Retention::class)->prune($this->team->id, true);

        $left = $this->inOrg(fn () => WebhookDelivery::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(['pending', 'sent'], $left, 'The waiting delivery and the recent one stay.');
    }
}
