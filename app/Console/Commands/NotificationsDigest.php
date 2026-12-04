<?php

namespace App\Console\Commands;

use App\Services\Notifications\Digest;
use Illuminate\Console\Command;

/** Sends the daily digest to the people who chose it. It sends mail, so it is classified ESSENTIAL. */
class NotificationsDigest extends Command
{
    protected $signature = 'assets:notifications-digest';

    protected $description = 'E-mail the daily digest of heads-ups to the people who chose it.';

    public function handle(Digest $digest): int
    {
        $this->info('Digests sent: '.$digest->send());

        return self::SUCCESS;
    }
}
