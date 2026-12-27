<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Notifications\Digest;
use Illuminate\Console\Command;

/** Sends the daily digest to the people who chose it. It sends mail, so it is classified ESSENTIAL. */
class NotificationsDigest extends Command
{
    protected $signature = 'assets:notifications-digest {--held : Only send what was held during quiet hours, to the people whose quiet hours have ended}';

    protected $description = 'E-mail the daily digest of heads-ups to the people who chose it.';

    public function handle(Digest $digest): int
    {
        if ($this->option('held')) {
            $this->info('Held mails sent: '.$digest->releaseQuiet());

            return self::SUCCESS;
        }

        $this->info('Digests sent: '.$digest->send());

        return self::SUCCESS;
    }
}
