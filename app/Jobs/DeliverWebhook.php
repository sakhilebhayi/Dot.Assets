<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\Webhooks\Webhooks;
use App\Support\CurrentOrganisation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** The first attempt at one webhook delivery. Later attempts are made by `assets:webhooks-deliver`, which waits as long as the backoff says. */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public int $deliveryId, public int $organisationId) {}

    public function handle(Webhooks $webhooks): void
    {
        CurrentOrganisation::run($this->organisationId, function () use ($webhooks): void {
            $delivery = WebhookDelivery::query()->where('status', 'pending')->find($this->deliveryId);

            if ($delivery !== null) {
                $webhooks->deliver($delivery);
            }
        });
    }
}
