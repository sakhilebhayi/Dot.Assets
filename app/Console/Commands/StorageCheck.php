<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Permission;
use App\Notifications\SupportNotice;
use App\Services\Notifications\NoticeEvents;
use App\Services\Operations\StorageUsage;
use App\Support\CurrentOrganisation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** Warns the administrators of an organisation whose private storage has reached a warning level (80% and 95% of the quota), once a week per level. It notifies: ESSENTIAL. */
class StorageCheck extends Command
{
    protected $signature = 'assets:storage-check';

    protected $description = 'Warn when an organisation is close to its storage quota.';

    public function handle(StorageUsage $storage): int
    {
        $warned = 0;

        foreach ($storage->organisationsWithFiles() as $organisation) {
            $level = $storage->warningLevel($organisation);

            if ($level === null || ! Cache::add("storage.warned.{$organisation}.{$level}", 1, now()->addWeek())) {
                continue;
            }

            CurrentOrganisation::run($organisation, function () use ($storage, $organisation, $level, &$warned): void {
                $people = NoticeEvents::people(Permission::OperationsManage);
                Notification::send($people, new SupportNotice('storage.warning', "Storage is {$level}% full", 'The files this organisation keeps have used '.$storage->percent($organisation).'% of its quota.', route('operations.storage')));
                $warned += $people->count();
            });
        }

        $this->info("Storage warnings sent: {$warned}");

        return self::SUCCESS;
    }
}
