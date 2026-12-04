<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Operations\Availability;
use Illuminate\Console\Command;

/** The availability heartbeat (spec section 34): proof the service was alive. Runs every few minutes and is kept on under the essential-only cron order (its name says why). */
class Heartbeat extends Command
{
    protected $signature = 'assets:heartbeat';

    protected $description = 'Record that the service is alive (availability).';

    public function handle(Availability $availability): int
    {
        $probe = $availability->heartbeat();
        $this->info('Alive: the database answered in '.$probe->latency_ms.' ms.');

        return $probe->ok ? self::SUCCESS : self::FAILURE;
    }
}
