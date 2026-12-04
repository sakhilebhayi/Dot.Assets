<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Automation\Automation;
use Illuminate\Console\Command;

/**
 * Hourly: run every automation rule whose day, week, month or quarter has not been spoken for yet (spec section 44). It sends notices, so it is ESSENTIAL
 * (tests/Feature/EssentialCronTest.php). A rule speaks once per period, so running this more often never repeats a notice.
 */
class AutomationRun extends Command
{
    protected $signature = 'assets:automation-run';

    protected $description = 'Run the automation rules that are due.';

    public function handle(Automation $automation): int
    {
        $ran = $automation->runDue();
        $this->info("Automation: {$ran} rule(s) ran.");

        return self::SUCCESS;
    }
}
