<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Audit\AuditLog;
use App\Support\CurrentOrganisation;
use App\Support\OperatorAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Outbound webhooks (spec sections 30 and 32). An endpoint is an https address, a signing secret and a list of events (WebhookEvents). New endpoints are OFF until
 * someone has sent a test and switched them on. Every delivery is signed, logged, retried with a growing wait, and never follows a redirect or reaches a private
 * address (UrlGuard). An endpoint that fails ten deliveries in a row is switched off and an operator alert is raised.
 *
 * Signature: header `X-Dot-Signature: t=<unix time>,v1=<hex>` where v1 = HMAC-SHA256 of "<t>.<raw body>" with the endpoint's secret. While a rotated secret is still
 * in its overlap day the header carries two v1 values (new first), so the receiver can switch over without dropping an event.
 */
class Webhooks
{
    public function __construct(private readonly AuditLog $audit, private readonly UrlGuard $guard) {}

    /**
     * @param  list<string>  $events
     * @return array{endpoint: WebhookEndpoint, secret: string}
     *
     * @throws ValidationException
     */
    public function create(User $actor, string $name, string $url, array $events): array
    {
        $this->checked($name, $url, $events);

        if (WebhookEndpoint::query()->count() >= (int) config('assets.webhooks.max_endpoints')) {
            throw ValidationException::withMessages(['name' => 'An organisation can have '.config('assets.webhooks.max_endpoints').' webhooks. Remove one first.']);
        }

        $secret = 'whsec_'.Str::random(40);
        $endpoint = WebhookEndpoint::query()->create(['name' => trim($name), 'url' => trim($url), 'secret' => $secret, 'events' => array_values(array_unique($events)), 'active' => false, 'created_by' => $actor->getKey()]);

        $this->audit->record('webhook.created', ['subject_type' => 'webhook_endpoint', 'subject_id' => (int) $endpoint->getKey(), 'actor' => $actor, 'after' => ['name' => $endpoint->name, 'host' => parse_url($endpoint->url, PHP_URL_HOST), 'events' => $endpoint->events]]);

        return ['endpoint' => $endpoint, 'secret' => $secret];
    }

    /** @param  list<string>  $events */
    public function update(User $actor, WebhookEndpoint $endpoint, string $name, string $url, array $events): WebhookEndpoint
    {
        $this->checked($name, $url, $events);
        $endpoint->forceFill(['name' => trim($name), 'url' => trim($url), 'events' => array_values(array_unique($events))])->save();
        $this->audit->record('webhook.updated', ['subject_type' => 'webhook_endpoint', 'subject_id' => (int) $endpoint->getKey(), 'actor' => $actor, 'after' => ['name' => $endpoint->name, 'host' => parse_url($endpoint->url, PHP_URL_HOST), 'events' => $endpoint->events]]);

        return $endpoint;
    }

    public function setActive(User $actor, WebhookEndpoint $endpoint, bool $active): WebhookEndpoint
    {
        if ($active) {
            try {
                $this->guard->assertSafe($endpoint->url);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['webhook' => $e->getMessage()]);
            }
        }

        $endpoint->forceFill(['active' => $active, 'failures' => $active ? 0 : $endpoint->failures, 'disabled_reason' => $active ? null : $endpoint->disabled_reason])->save();
        $this->audit->record($active ? 'webhook.switched_on' : 'webhook.switched_off', ['subject_type' => 'webhook_endpoint', 'subject_id' => (int) $endpoint->getKey(), 'actor' => $actor]);

        return $endpoint;
    }

    /** A new secret; the old one still signs for a day, so the receiver can change over. Shown once. */
    public function rotate(User $actor, WebhookEndpoint $endpoint): string
    {
        $secret = 'whsec_'.Str::random(40);
        $endpoint->forceFill(['previous_secret' => $endpoint->secret, 'previous_secret_expires_at' => now()->addHours((int) config('assets.webhooks.secret_overlap_hours')), 'secret' => $secret])->save();
        $this->audit->record('webhook.secret_rotated', ['subject_type' => 'webhook_endpoint', 'subject_id' => (int) $endpoint->getKey(), 'actor' => $actor]);

        return $secret;
    }

    public function delete(User $actor, WebhookEndpoint $endpoint): void
    {
        $id = (int) $endpoint->getKey();
        $name = $endpoint->name;
        WebhookDelivery::query()->where('endpoint_id', $id)->delete();
        $endpoint->delete();
        $this->audit->record('webhook.deleted', ['subject_type' => 'webhook_endpoint', 'subject_id' => $id, 'actor' => $actor, 'after' => ['name' => $name]]);
    }

    /**
     * Something happened (an audit entry was written): queue one delivery for every active endpoint that asked for it. Called after the commit that wrote the entry.
     * It never throws: telling the outside world is not allowed to break the work that was done.
     */
    public function emit(string $action, int $organisationId, ?string $subjectType, ?int $subjectId, ?CarbonImmutable $at = null): void
    {
        if (! WebhookEvents::exists($action)) {
            return;
        }

        try {
            CurrentOrganisation::run($organisationId, function () use ($action, $organisationId, $subjectType, $subjectId, $at): void {
                foreach (WebhookEndpoint::query()->where('active', true)->get() as $endpoint) {
                    if (! in_array($action, $endpoint->events ?? [], true)) {
                        continue;
                    }

                    $delivery = $this->queue($endpoint, $action, ['organisation_id' => $organisationId, 'subject' => ['type' => $subjectType, 'id' => $subjectId], 'occurred_at' => ($at ?? CarbonImmutable::now())->toAtomString()]);
                    DeliverWebhook::dispatch((int) $delivery->getKey(), $organisationId);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  array<string, mixed>  $data */
    public function queue(WebhookEndpoint $endpoint, string $event, array $data): WebhookDelivery
    {
        $id = (string) Str::uuid();

        return WebhookDelivery::query()->create([
            'endpoint_id' => $endpoint->getKey(), 'event' => $event, 'event_id' => $id, 'payload' => ['id' => $id, 'event' => $event] + $data, 'status' => 'pending', 'next_attempt_at' => now(),
        ]);
    }

    /** A test event, sent now whatever the endpoint's state, so the owner can see it work before switching it on. */
    public function ping(User $actor, WebhookEndpoint $endpoint): WebhookDelivery
    {
        $delivery = $this->queue($endpoint, 'ping', ['organisation_id' => CurrentOrganisation::id(), 'occurred_at' => now()->toAtomString()]);
        $this->deliver($delivery, true);
        $this->audit->record('webhook.tested', ['subject_type' => 'webhook_endpoint', 'subject_id' => (int) $endpoint->getKey(), 'actor' => $actor]);

        return $delivery->fresh();
    }

    /** Try one delivery now. Returns whether it reached the receiver. */
    public function deliver(WebhookDelivery $delivery, bool $test = false): bool
    {
        $endpoint = WebhookEndpoint::query()->find($delivery->endpoint_id);

        if ($endpoint === null || (! $test && ! $endpoint->active)) {
            $delivery->forceFill(['status' => 'cancelled', 'next_attempt_at' => null, 'error' => 'The endpoint is off or gone.'])->save();

            return false;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $attempts = $delivery->attempts + 1;
        $code = null;
        $error = null;

        try {
            $target = $this->guard->assertSafe($endpoint->url);
            $response = Http::timeout((int) config('assets.webhooks.timeout_seconds'))->connectTimeout(5)->withoutRedirecting()->withOptions(['curl' => [CURLOPT_RESOLVE => $target['resolve']]])
                ->withHeaders($this->headers($endpoint, $delivery, $body))->withBody($body, 'application/json')->post($endpoint->url);
            $code = $response->status();

            if (! $response->successful()) {
                $error = 'The receiver answered '.$code.'.';
            }
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Could not reach the receiver ('.class_basename($e).').';
        }

        $ok = $error === null;
        $endpoint->forceFill(['last_delivery_at' => now()] + ($test ? [] : ['failures' => $ok ? 0 : $endpoint->failures + 1]))->save();

        $delivery->forceFill([
            'attempts' => $attempts, 'response_code' => $code, 'error' => $ok ? null : mb_substr((string) $error, 0, 200),
            'status' => $ok ? 'sent' : ($attempts >= (int) config('assets.webhooks.attempts') || $test ? 'failed' : 'pending'),
            'delivered_at' => $ok ? now() : null,
            'next_attempt_at' => $ok || $test || $attempts >= (int) config('assets.webhooks.attempts') ? null : now()->addMinutes((int) (config('assets.webhooks.backoff_minutes')[$attempts - 1] ?? 360)),
        ])->save();

        if (! $ok && ! $test && $endpoint->active && $endpoint->failures >= (int) config('assets.webhooks.disable_after')) {
            $endpoint->forceFill(['active' => false, 'disabled_reason' => 'Switched off after '.$endpoint->failures.' failed deliveries in a row.'])->save();
            $this->audit->record('webhook.disabled', ['subject_type' => 'webhook_endpoint', 'subject_id' => (int) $endpoint->getKey(), 'actor' => null, 'after' => ['failures' => $endpoint->failures], 'source' => 'console']);
            OperatorAlert::raise('A webhook was switched off', 'The webhook "'.$endpoint->name.'" (organisation '.$endpoint->organisation_id.') failed '.$endpoint->failures.' deliveries in a row and was switched off.');
        }

        return $ok;
    }

    /** Deliveries that are waiting and due, oldest first (the queue sends most at once; this catches retries and anything the queue lost). */
    public function deliverDue(int $limit = 100): int
    {
        $sent = 0;

        foreach (DB::table('webhook_deliveries')->where('status', 'pending')->where('next_attempt_at', '<=', now())->distinct()->pluck('organisation_id') as $organisation) {
            CurrentOrganisation::run((int) $organisation, function () use ($limit, &$sent): void {
                foreach (WebhookDelivery::query()->where('status', 'pending')->where('next_attempt_at', '<=', now())->orderBy('id')->limit($limit)->get() as $delivery) {
                    $this->deliver($delivery) && $sent++;
                }
            });
        }

        return $sent;
    }

    /** @return array<string, string> */
    private function headers(WebhookEndpoint $endpoint, WebhookDelivery $delivery, string $body): array
    {
        $t = time();
        $signature = "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", $endpoint->secret);

        if ($endpoint->previous_secret !== null && $endpoint->previous_secret_expires_at?->isFuture()) {
            $signature .= ',v1='.hash_hmac('sha256', "{$t}.{$body}", $endpoint->previous_secret);
        }

        return ['User-Agent' => 'Dot-Assets-Webhook/1', 'X-Dot-Event' => $delivery->event, 'X-Dot-Delivery' => $delivery->event_id, 'X-Dot-Signature' => $signature];
    }

    /**
     * @param  list<string>  $events
     *
     * @throws ValidationException
     */
    private function checked(string $name, string $url, array $events): void
    {
        if (trim($name) === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Give the webhook a name of up to 120 characters.']);
        }

        try {
            $this->guard->validateShape($url);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        if ($events === [] || array_filter($events, fn ($e) => ! WebhookEvents::exists((string) $e)) !== []) {
            throw ValidationException::withMessages(['events' => 'Choose at least one event from the list.']);
        }
    }
}
