<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Reports\ReportDelivery;
use App\Support\CurrentOrganisation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Delivers the scheduled reports that are due, to the person who kept each schedule. It sends mail, so it is classified ESSENTIAL. */
class ReportsDeliver extends Command
{
    protected $signature = 'assets:reports-deliver';

    protected $description = 'E-mail the scheduled reports that are due to the people who kept them.';

    public function handle(ReportDelivery $delivery): int
    {
        $sent = 0;

        foreach (DB::table('report_schedules')->where('active', true)->distinct()->pluck('organisation_id') as $organisation) {
            $sent += CurrentOrganisation::run((int) $organisation, fn () => $delivery->deliverDue());
        }

        $this->info("Scheduled reports sent: {$sent}");

        return self::SUCCESS;
    }
}
