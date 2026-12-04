<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Webhooks\Webhooks;
use Illuminate\Console\Command;

/** Every five minutes: send the webhook deliveries that are waiting (first attempts the queue missed, and retries whose wait is over). It sends data out, so it is essential. */
class WebhooksDeliver extends Command
{
    protected $signature = 'assets:webhooks-deliver';

    protected $description = 'Send the webhook deliveries that are due.';

    public function handle(Webhooks $webhooks): int
    {
        $this->info('Webhooks: '.$webhooks->deliverDue().' delivered.');

        return self::SUCCESS;
    }
}
