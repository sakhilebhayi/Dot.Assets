<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SupportStatus;
use App\Services\Support\SupportEvaluator;
use App\Support\CurrentOrganisation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The service-level evaluator (spec section 21), for every organisation that has calls still open or waiting for confirmation: stamps the warnings and breaches once
 * and tells the right people (in the app), and closes resolved calls nobody answered. Scheduled every few minutes; classified ESSENTIAL because its whole job is to
 * notify (see tests/Feature/EssentialCronTest.php and docs/programme/P6_REPORT.md).
 */
class SupportEvaluate extends Command
{
    protected $signature = 'assets:support-evaluate';

    protected $description = 'Warn about and record support calls that reach their response or resolution target, and close resolved calls nobody answered.';

    public function handle(): int
    {
        $statuses = array_map(fn (SupportStatus $s) => $s->value, array_filter(SupportStatus::cases(), fn (SupportStatus $s) => $s->isOpen() || $s === SupportStatus::Resolved));
        $organisations = DB::table('support_calls')->whereIn('status', $statuses)->distinct()->orderBy('organisation_id')->pluck('organisation_id');
        $total = ['warnings' => 0, 'breaches' => 0, 'closed' => 0];

        foreach ($organisations as $organisation) {
            $counts = CurrentOrganisation::run((int) $organisation, fn () => app(SupportEvaluator::class)->run());

            foreach ($counts as $key => $n) {
                $total[$key] += $n;
            }
        }

        $this->info("Support: {$total['warnings']} warning(s), {$total['breaches']} breach(es), {$total['closed']} call(s) closed, across {$organisations->count()} organisation(s).");

        return self::SUCCESS;
    }
}
