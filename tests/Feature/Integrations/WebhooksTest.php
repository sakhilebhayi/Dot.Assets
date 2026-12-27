<?php

namespace Tests\Feature\Integrations;

use App\Enums\Role;
use App\Models\AuditEntry;
use App\Models\RoleAssignment;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Register\AssetChanges;
use App\Services\Webhooks\UrlGuard;
use App\Services\Webhooks\Webhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** Webhooks (P11): signed, retried, logged, never to a private address, and only for what the audit trail says happened. */
class WebhooksTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
        config(['queue.default' => 'sync']);
        $this->resolving(['hooks.example.com' => ['93.184.216.34']]);
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    /** @param  array<string, list<string>>  $map */
    private function resolving(array $map): void
    {
        $this->app->instance(UrlGuard::class, new class($map) extends UrlGuard
        {
            /** @param  array<string, list<string>>  $map */
            public function __construct(private array $map) {}

            protected function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        });
    }

    private function hooks(): Webhooks
    {
        return app(Webhooks::class);
    }

    /** @param  list<string>  $events */
    private function endpoint(array $events = ['asset.created'], bool $on = true, string $url = 'https://hooks.example.com/dot'): array
    {
        return $this->inOrg(function () use ($events, $on, $url) {
            $made = $this->hooks()->create($this->admin, 'Finance system', $url, $events);

            if ($on) {
                $this->hooks()->setActive($this->admin, $made['endpoint'], true);
            }

            return [$made['endpoint']->fresh(), $made['secret']];
        });
    }

    public function test_a_new_webhook_is_off_its_secret_is_shown_once_and_stored_encrypted(): void
    {
        [$endpoint, $secret] = $this->endpoint(on: false);

        $this->assertFalse($endpoint->active);
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertStringNotContainsString($secret, (string) DB::table('webhook_endpoints')->value('secret'));
        $this->assertSame($secret, $endpoint->secret);
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'webhook.created')->exists()));
        $this->assertStringNotContainsString($secret, (string) json_encode($this->inOrg(fn () => AuditEntry::query()->get()->toArray())));
    }

    /** @return array<string, array{0: string}> */
    public static function badUrls(): array
    {
        return [
            'plain http' => ['http://hooks.example.com/x'], 'an IP address' => ['https://93.184.216.34/x'], 'loopback name' => ['https://localhost/x'], 'no dot' => ['https://intranet/x'],
            'a private suffix' => ['https://erp.internal/x'], 'credentials' => ['https://user:pass@hooks.example.com/x'], 'a high port' => ['https://hooks.example.com:8080/x'], 'not a url' => ['hooks'],
            'IPv6' => ['https://[::1]/x'],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_an_unsafe_address_is_refused_when_the_webhook_is_made(string $url): void
    {
        $this->expectException(ValidationException::class);
        $this->inOrg(fn () => $this->hooks()->create($this->admin, 'Bad', $url, ['asset.created']));
    }

    public function test_the_address_guard_knows_private_and_reserved_ranges(): void
    {
        foreach (['10.0.0.1', '192.168.1.1', '172.16.5.5', '127.0.0.1', '169.254.169.254', '0.0.0.0', '100.64.0.1', '::1', 'fe80::1', 'fc00::1', 'fd12:3456::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1', '2001:db8::1', 'not-an-ip', '::ffff:a00:1', '64:ff9b::a00:1', '64:ff9b::7f00:1', '64:ff9b::a9fe:a9fe', '64:ff9b:1::1', '2002:a00:1::1', '2002:7f00:1::1', '2002:a9fe:a9fe::1', '2001:0:4136:e378:8000:63bf:3fff:fdd2', '::10.0.0.1'] as $ip) {
            $this->assertFalse(UrlGuard::isPublic($ip), $ip);
        }

        foreach (['8.8.8.8', '93.184.216.34', '1.1.1.1', '2606:4700:4700::1111', '64:ff9b::808:808', '2002:808:808::1'] as $ip) {
            $this->assertTrue(UrlGuard::isPublic($ip), $ip);
        }
    }

    public function test_a_name_that_resolves_to_a_private_address_is_never_called(): void
    {
        Http::fake();
        $this->resolving(['hooks.example.com' => ['93.184.216.34'], 'evil.example.com' => ['93.184.216.34', '10.0.0.5']]);
        [$endpoint] = $this->endpoint(on: false);
        $this->inOrg(fn () => $endpoint->forceFill(['url' => 'https://evil.example.com/x', 'active' => true])->save());

        $delivery = $this->inOrg(function () use ($endpoint) {
            $d = $this->hooks()->queue($endpoint->fresh(), 'asset.created', ['subject' => ['type' => 'asset', 'id' => 1]]);
            $this->hooks()->deliver($d);

            return $d->fresh();
        });

        $this->assertSame('pending', $delivery->status);
        $this->assertStringContainsString('private or reserved', (string) $delivery->error);
        Http::assertNothingSent();

        $this->expectException(ValidationException::class);
        $this->inOrg(fn () => $this->hooks()->setActive($this->admin, $endpoint->fresh(), true));
    }

    public function test_an_audit_event_the_endpoint_asked_for_is_delivered_signed_and_carries_no_register_values(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);
        [$endpoint, $secret] = $this->endpoint(['asset.created']);

        $asset = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'A very private description', 'acquisition_cost_cents' => 99999900]);

        Http::assertSent(function (HttpRequest $request) use ($secret, $asset) {
            $body = $request->body();
            [$t, $v1] = $this->parseSignature($request->header('X-Dot-Signature')[0]);
            $payload = json_decode($body, true);

            return $payload['event'] === 'asset.created' && $payload['subject']['id'] === $asset->id && $payload['subject']['type'] === 'asset'
                && hash_equals(hash_hmac('sha256', "{$t}.{$body}", $secret), $v1[0]) && ! str_contains($body, 'private description') && ! str_contains($body, '99999900')
                && $request->header('X-Dot-Event')[0] === 'asset.created' && $request->header('X-Dot-Delivery')[0] === $payload['id'];
        });

        $d = WebhookDelivery::query()->withoutGlobalScopes()->where('endpoint_id', $endpoint->id)->firstOrFail();
        $this->assertSame('sent', $d->status);
        $this->assertSame(200, $d->response_code);
    }

    /** @return array{0: string, 1: list<string>} */
    private function parseSignature(string $header): array
    {
        preg_match('/t=(\d+)/', $header, $t);
        preg_match_all('/v1=([0-9a-f]{64})/', $header, $v);

        return [$t[1], $v[1]];
    }

    public function test_only_active_endpoints_that_asked_for_the_event_and_only_in_their_own_organisation_hear_of_it(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        [$on] = $this->endpoint(['asset.created']);
        [$wrongEvent] = $this->endpoint(['incident.declared']);
        [$off] = $this->endpoint(['asset.created'], false);

        [$teamB, $ownerB] = $this->company('Other Ltd');
        $this->inOrg(fn () => RoleAssignment::query()->create(['user_id' => $ownerB->id, 'role' => Role::SystemAdministrator]), $teamB);
        $made = $this->inOrg(fn () => $this->hooks()->create($ownerB->fresh(), 'Theirs', 'https://hooks.example.com/theirs', ['asset.created']), $teamB);
        $this->inOrg(fn () => $this->hooks()->setActive($ownerB->fresh(), $made['endpoint'], true), $teamB);

        $this->approvedAsset($this->team, $this->admin, $this->assetManager);

        $rows = WebhookDelivery::query()->withoutGlobalScopes()->where('event', 'asset.created')->pluck('endpoint_id')->unique()->all();
        $this->assertSame([$on->id], $rows);
        $this->assertNotContains($made['endpoint']->id, $rows);
    }

    public function test_an_action_that_was_rolled_back_is_never_announced(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $this->endpoint(['asset.created']);

        try {
            DB::transaction(function () {
                $this->inOrg(fn () => app(AssetChanges::class)->create($this->admin, ['description' => 'Never happened']));

                throw new \RuntimeException('Roll back');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(0, WebhookDelivery::query()->withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_a_failing_receiver_is_retried_with_a_growing_wait_then_gives_up(): void
    {
        Http::fake(['*' => Http::response('no', 500)]);
        [$endpoint] = $this->endpoint(['asset.created']);
        $this->approvedAsset($this->team, $this->admin, $this->assetManager);

        $d = WebhookDelivery::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame('pending', $d->status);
        $this->assertSame(1, $d->attempts);
        $this->assertSame(500, $d->response_code);
        $this->assertEquals(now()->addMinutes(1)->format('Y-m-d H:i'), $d->next_attempt_at->format('Y-m-d H:i'));

        // Not due yet: the sweep leaves it.
        $this->assertSame(0, $this->hooks()->deliverDue());
        $this->assertSame(1, $d->fresh()->attempts);

        foreach ([1, 5, 30, 120, 360] as $i => $minutes) {
            $this->travel($minutes + 1)->minutes();
            $this->hooks()->deliverDue();
            $this->assertSame($i + 2, $d->fresh()->attempts);
        }

        $final = $d->fresh();
        $this->assertSame('failed', $final->status);
        $this->assertNull($final->next_attempt_at);
        $this->assertSame(6, $final->attempts);
    }

    public function test_ten_failures_in_a_row_switch_the_endpoint_off_and_raise_an_alert(): void
    {
        Http::fake(['*' => Http::response('no', 503)]);
        Log::spy();
        [$endpoint] = $this->endpoint(['asset.created']);
        $this->inOrg(fn () => $endpoint->forceFill(['failures' => 9])->save());

        $this->approvedAsset($this->team, $this->admin, $this->assetManager);

        $fresh = $this->inOrg(fn () => WebhookEndpoint::query()->find($endpoint->id));
        $this->assertFalse($fresh->active);
        $this->assertStringContainsString('failed deliveries in a row', (string) $fresh->disabled_reason);
        Log::shouldHaveReceived('critical')->withArgs(fn ($m) => $m === 'A webhook was switched off')->once();
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'webhook.disabled')->exists()));
    }

    public function test_a_success_clears_the_failure_count(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        [$endpoint] = $this->endpoint(['asset.created']);
        $this->inOrg(fn () => $endpoint->forceFill(['failures' => 4])->save());

        $this->approvedAsset($this->team, $this->admin, $this->assetManager);

        $this->assertSame(0, (int) $this->inOrg(fn () => WebhookEndpoint::query()->find($endpoint->id)->failures));
    }

    public function test_a_redirect_is_not_followed_and_counts_as_a_failure(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest'])]);
        [$endpoint] = $this->endpoint(['asset.created']);
        $this->approvedAsset($this->team, $this->admin, $this->assetManager);

        $d = WebhookDelivery::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame('pending', $d->status);
        $this->assertSame(302, $d->response_code);
        Http::assertSentCount(1);
    }

    public function test_a_rotated_secret_signs_twice_for_a_day_then_once(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        [$endpoint, $old] = $this->endpoint(['asset.created']);
        $new = $this->inOrg(fn () => $this->hooks()->rotate($this->admin, $endpoint->fresh()));
        $this->assertNotSame($old, $new);

        $this->approvedAsset($this->team, $this->admin, $this->assetManager);

        Http::assertSent(function (HttpRequest $r) use ($old, $new) {
            [$t, $v1] = $this->parseSignature($r->header('X-Dot-Signature')[0]);

            return count($v1) === 2 && $v1[0] === hash_hmac('sha256', "{$t}.{$r->body()}", $new) && $v1[1] === hash_hmac('sha256', "{$t}.{$r->body()}", $old);
        });

        $this->travel(25)->hours();
        $this->inOrg(function () use ($endpoint) {
            $d = $this->hooks()->queue($endpoint->fresh(), 'asset.created', ['subject' => ['type' => 'asset', 'id' => 1]]);
            $this->hooks()->deliver($d);
        });

        Http::assertSent(fn (HttpRequest $r) => count($this->parseSignature($r->header('X-Dot-Signature')[0])[1]) === 1);
    }

    public function test_a_test_event_goes_to_an_endpoint_that_is_off_and_does_not_count_against_it(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        [$endpoint] = $this->endpoint(on: false);
        $delivery = $this->inOrg(fn () => $this->hooks()->ping($this->admin, $endpoint->fresh()));

        $this->assertSame('ping', $delivery->event);
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(0, (int) $this->inOrg(fn () => WebhookEndpoint::query()->find($endpoint->id)->failures));
    }

    public function test_events_outside_the_catalogue_are_not_accepted(): void
    {
        $this->expectException(ValidationException::class);
        $this->inOrg(fn () => $this->hooks()->create($this->admin, 'x', 'https://hooks.example.com/x', ['user.password_changed']));
    }

    public function test_a_delivery_for_an_endpoint_that_was_switched_off_is_cancelled_not_sent(): void
    {
        Http::fake();
        [$endpoint] = $this->endpoint(['asset.created']);
        $d = $this->inOrg(fn () => $this->hooks()->queue($endpoint, 'asset.created', ['subject' => ['type' => 'asset', 'id' => 1]]));
        $this->inOrg(fn () => $this->hooks()->setActive($this->admin, $endpoint->fresh(), false));

        $this->hooks()->deliverDue();

        $this->assertSame('cancelled', $d->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_the_screens_work_for_the_administrator_and_a_viewer_cannot_change_anything(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        [$endpoint] = $this->endpoint(['asset.created'], false);

        $this->actingAs($this->admin)->get('/integrations/webhooks')->assertOk()->assertSee('Finance system');
        $this->actingAs($this->admin)->get('/integrations/webhooks/'.$endpoint->id)->assertOk()->assertSee('How to check a delivery');

        $made = $this->actingAs($this->admin)->post('/integrations/webhooks', ['name' => 'Second', 'url' => 'https://hooks.example.com/second', 'events' => ['asset.created']])->assertOk()->assertSee('whsec_');
        $this->assertStringNotContainsString('whsec_', $this->actingAs($this->admin)->get('/integrations/webhooks')->getContent());
        unset($made);

        $this->actingAs($this->admin)->post('/integrations/webhooks/'.$endpoint->id.'/ping')->assertRedirect();
        $this->actingAs($this->admin)->post('/integrations/webhooks/'.$endpoint->id.'/activate')->assertRedirect();
        $this->actingAs($this->admin)->post('/integrations/webhooks/'.$endpoint->id.'/rotate')->assertOk()->assertSee('whsec_');

        $viewer = $this->member($this->team, Role::AssetManager);
        $this->actingAs($viewer)->get('/integrations/webhooks')->assertOk()->assertDontSee('Set up a webhook');
        $this->actingAs($viewer)->post('/integrations/webhooks', ['name' => 'x', 'url' => 'https://hooks.example.com/x', 'events' => ['asset.created']])->assertForbidden();
        $this->actingAs($viewer)->post('/integrations/webhooks/'.$endpoint->id.'/rotate')->assertForbidden();
        $this->actingAs($viewer)->delete('/integrations/webhooks/'.$endpoint->id)->assertForbidden();
        $this->actingAs($this->requester)->get('/integrations/webhooks')->assertForbidden();

        $this->actingAs($this->admin)->delete('/integrations/webhooks/'.$endpoint->id)->assertRedirect(route('webhooks.index'));
        $this->assertNull($this->inOrg(fn () => WebhookEndpoint::query()->find($endpoint->id)));
    }
}
