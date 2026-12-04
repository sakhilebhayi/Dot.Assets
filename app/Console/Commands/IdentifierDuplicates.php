<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lists asset numbers, barcodes and RFID tags that differ only by the case of their letters inside one company. Since round 4 a new one cannot be made, but
 * rows made before it can exist, and every lookup (scan, import, disposal, reconciliation) is case-insensitive, so they can pick the wrong asset. It only
 * reads: nothing is renamed or deleted, because choosing which asset keeps the tag is a person's decision.
 */
class IdentifierDuplicates extends Command
{
    protected $signature = 'assets:identifier-duplicates';

    protected $description = 'List asset numbers, barcodes and RFID tags that differ only in letter case (read-only).';

    public function handle(): int
    {
        $found = 0;

        foreach (['asset_number', 'barcode', 'rfid_tag'] as $column) {
            $rows = DB::table('assets')->selectRaw("organisation_id, lower({$column}) as k, count(*) as n")->whereNotNull($column)->where($column, '<>', '')
                ->groupBy('organisation_id')->groupByRaw("lower({$column})")->havingRaw('count(*) > 1')->get();

            foreach ($rows as $row) {
                $found++;
                $ids = DB::table('assets')->where('organisation_id', $row->organisation_id)->whereRaw("lower({$column}) = ?", [$row->k])->orderBy('id')->pluck('id')->implode(', ');
                $this->warn("Organisation {$row->organisation_id}: {$column} \"{$row->k}\" is held by {$row->n} assets (ids {$ids}).");
            }
        }

        $found === 0 ? $this->info('No identifiers collide by letter case.') : $this->line('Nothing was changed. Decide which asset keeps each one, then edit the others.');

        return self::SUCCESS;
    }
}
