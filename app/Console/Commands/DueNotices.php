<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Permission;
use App\Models\Movement;
use App\Notifications\SupportNotice;
use App\Services\Maintenance\Maintenance;
use App\Services\Movement\Movements;
use App\Services\Notifications\NoticeEvents;
use App\Support\CurrentOrganisation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Daily, for every organisation: make the work orders of maintenance plans that have fallen due, tell the people who plan maintenance what is due or overdue, and tell the
 * requester of a movement that is overdue (once). It notifies, so it is classified ESSENTIAL (tests/Feature/EssentialCronTest.php).
 */
class DueNotices extends Command
{
    protected $signature = 'assets:due-notices';

    protected $description = 'Make due maintenance work orders and send the due and overdue heads-ups.';

    public function handle(Maintenance $maintenance, Movements $movements): int
    {
        $organisations = DB::table('maintenance_plans')->distinct()->pluck('organisation_id')->merge(DB::table('movements')->distinct()->pluck('organisation_id'))->unique()->values();
        $made = 0;
        $told = 0;

        foreach ($organisations as $organisation) {
            CurrentOrganisation::run((int) $organisation, function () use ($maintenance, $movements, &$made, &$told): void {
                $new = $maintenance->generateDue();
                $overdue = $maintenance->overdueCount();
                $made += $new;

                if ($new > 0 || $overdue > 0) {
                    $people = NoticeEvents::people(Permission::MaintenanceManage);

                    if ($people->isNotEmpty()) {
                        Notification::send($people, new SupportNotice('maintenance.due', 'Maintenance is due', "{$new} new work ".($new === 1 ? 'order' : 'orders').", {$overdue} overdue.", route('maintenance.index')));
                        $told += $people->count();
                    }
                }

                foreach ($movements->overdue()->get() as $movement) {
                    /** @var Movement $movement */
                    if (Cache::add('notified.movement.overdue.'.$movement->getKey(), 1, now()->addDays(30))) {
                        Notification::send($movement->requester()->get(), new SupportNotice('movement.overdue', 'A movement is overdue', 'Assets you asked to be moved have not arrived.', route('movements.show', $movement)));
                        $told++;
                    }
                }
            });
        }

        $this->info("Due notices: {$made} work order(s) made, {$told} notice(s) sent, across {$organisations->count()} organisation(s).");

        return self::SUCCESS;
    }
}
