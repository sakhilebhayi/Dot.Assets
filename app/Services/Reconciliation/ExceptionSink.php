<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\ExceptionStatus;
use App\Enums\ReconClass;
use App\Models\ReconciliationRun;
use Illuminate\Support\Facades\DB;

/**
 * Where a run writes its exceptions: buffered, numbered per organisation (EX-000001, never reused) and inserted in chunks, so a run of 50,000 assets holds a few
 * hundred rows in memory at a time. Counts per class are kept as it goes (the run's summary).
 */
class ExceptionSink
{
    private const CHUNK = 500;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    /** @var array<string, int> */
    private array $counts = [];

    private string $now;

    private ?string $dueOn;

    public function __construct(private readonly ReconciliationRun $run, int $dueDays)
    {
        $this->now = now()->format('Y-m-d H:i:s');
        $this->dueOn = $dueDays > 0 ? now()->addDays($dueDays)->toDateString() : null;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return int the exception's id is not known until the chunk is written; this returns the running count
     */
    public function add(ReconClass $class, string $assetNumber, array $detail = [], ?int $assetId = null, ?int $financialLineId = null, ?int $registerCents = null, ?int $financeCents = null, ?string $layer = null, ?int $confidence = null, bool $isAddition = false): int
    {
        $this->buffer[] = [
            'organisation_id' => $this->run->organisation_id, 'run_id' => $this->run->getKey(), 'class' => $class->value, 'status' => ExceptionStatus::Open->value,
            'asset_id' => $assetId, 'financial_line_id' => $financialLineId, 'asset_number' => mb_substr($assetNumber, 0, 80), 'match_layer' => $layer, 'confidence' => $confidence,
            'register_cents' => $registerCents, 'finance_cents' => $financeCents,
            'difference_cents' => $registerCents !== null && $financeCents !== null ? $registerCents - $financeCents : null,
            'detail' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'is_addition' => $isAddition,
            'due_on' => $this->dueOn, 'created_at' => $this->now, 'updated_at' => $this->now,
        ];

        $this->counts[$class->value] = ($this->counts[$class->value] ?? 0) + 1;

        if (count($this->buffer) >= self::CHUNK) {
            $this->flush();
        }

        return array_sum($this->counts);
    }

    public function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $rows = $this->buffer;
        $this->buffer = [];

        DB::transaction(function () use ($rows): void {
            $first = $this->reserve(count($rows));

            foreach ($rows as $i => $row) {
                $rows[$i]['number'] = $first + $i;
            }

            DB::table('reconciliation_exceptions')->insert($rows);
        });
    }

    public function organisationId(): int
    {
        return (int) $this->run->organisation_id;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->counts;
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    /** The next block of exception numbers for this organisation: one atomic increment, so two runs at once never share a number. */
    private function reserve(int $count): int
    {
        $organisation = $this->run->organisation_id;

        DB::table('reconciliation_counters')->insertOrIgnore(['organisation_id' => $organisation, 'last_number' => 0]);
        DB::table('reconciliation_counters')->where('organisation_id', $organisation)->update(['last_number' => DB::raw('last_number + '.(int) $count)]);

        return (int) DB::table('reconciliation_counters')->where('organisation_id', $organisation)->value('last_number') - $count + 1;
    }
}
