<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Audit\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Walks every audit chain (or one) and fails, with the first broken entry, if any has been changed, removed or reordered. Safe to run at any time; it only reads. */
class AuditVerify extends Command
{
    protected $signature = 'assets:audit-verify {organisation? : only this organisation\'s chain (an InfoDot company id in this database)}';

    protected $description = 'Verify the hash chain of the audit trail.';

    public function handle(AuditLog $audit): int
    {
        $chains = $this->argument('organisation') !== null
            ? [(int) $this->argument('organisation')]
            // Chains are found from the entries as well as from the head pointers: a deleted pointer must not hide a chain that has entries (round 3 review).
            : DB::table('audit_chains')->select('chain')->union(DB::table('audit_entries')->select('chain')->distinct())->orderBy('chain')->pluck('chain')->map(fn ($c) => (int) $c)->unique()->values()->all();

        if ($chains === []) {
            $this->info('There is no audit trail yet.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($chains as $chain) {
            $result = $audit->verify($chain === 0 ? null : $chain);
            $line = ($chain === 0 ? 'Platform events' : "Organisation {$chain}").': '.$result['message'];
            $result['ok'] ? $this->info($line) : $this->error($line);
            $failed += $result['ok'] ? 0 : 1;
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
