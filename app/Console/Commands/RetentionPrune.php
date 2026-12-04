<?php

namespace App\Console\Commands;

use App\Models\RetentionSetting;
use App\Services\Operations\Retention;
use Illuminate\Console\Command;

/** Deletes what has passed an organisation's retention period. A period of 0 (the default) keeps everything, so with nothing set this command deletes nothing. */
class RetentionPrune extends Command
{
    protected $signature = 'assets:retention-prune {--dry-run : Count what would be deleted, delete nothing}';

    protected $description = 'Delete records that have passed their retention period (0 days = keep for ever).';

    public function handle(Retention $retention): int
    {
        $apply = ! $this->option('dry-run');
        $organisations = RetentionSetting::query()->withoutGlobalScopes()->where('days', '>', 0)->distinct()->pluck('organisation_id');
        $total = 0;

        foreach ($organisations as $organisation) {
            foreach ($retention->prune((int) $organisation, $apply) as $category => $count) {
                if ($count > 0) {
                    $this->line(($apply ? 'Deleted ' : 'Would delete ')."{$count} from {$category} (organisation {$organisation})");
                    $total += $count;
                }
            }
        }

        $this->info(($apply ? 'Deleted ' : 'Would delete ').$total.' record(s). '.($organisations->isEmpty() ? 'No retention period is set, so nothing is ever deleted.' : ''));

        return self::SUCCESS;
    }
}
