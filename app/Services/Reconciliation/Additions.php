<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Enums\ReconClass;
use App\Models\Asset;
use App\Models\LedgerLine;
use App\Models\ReconciliationRun;
use Illuminate\Support\Facades\DB;

/**
 * The current-year additions module (spec section 13): what the ledger says was acquired in the period, what the register says, what finance says, how much of
 * it was physically verified, what has no financial record, what appears twice and where the totals differ. Every figure is counted from the data.
 */
class Additions
{
    /**
     * @param  array<int, int>  $matched  asset id => financial line id
     * @param  array<int, true>  $verified  asset ids with a current verification record in the chosen project
     * @param  array<string, int|bool>  $rules
     * @return array<string, mixed>
     */
    public function run(ReconciliationRun $run, array $matched, array $verified, ExceptionSink $sink, array $rules): array
    {
        $start = $run->period_start->toDateString();
        $end = $run->period_end->toDateString();

        $assets = Asset::query()->forOrganisation($run->organisation_id)
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhere('lifecycle', AssetLifecycle::Disposed->value))
            ->where('pending_approval', false)
            ->whereBetween('acquisition_date', [$start, $end])
            ->when($run->department_id !== null, fn ($q) => $q->where('department_id', $run->department_id))
            ->when($run->cost_centre_id !== null, fn ($q) => $q->where('cost_centre_id', $run->cost_centre_id));

        $registerCount = 0;
        $registerCost = 0;
        $verifiedCount = 0;
        $firstBy = [];
        $duplicates = 0;

        foreach ($assets->select(['id', 'asset_number', 'serial_number', 'description', 'acquisition_date', 'acquisition_cost_cents'])->orderBy('id')->toBase()->cursor() as $row) {
            $registerCount++;
            $registerCost += (int) $row->acquisition_cost_cents;
            $id = (int) $row->id;

            if (isset($verified[$id])) {
                $verifiedCount++;
            }

            $keys = [];
            $serial = mb_strtolower(trim((string) $row->serial_number));

            if ($serial !== '') {
                $keys[] = 's|'.$serial;
            }

            $keys[] = 'd|'.sha1(mb_strtolower(trim((string) $row->description)).'|'.substr((string) $row->acquisition_date, 0, 10).'|'.(int) $row->acquisition_cost_cents);

            foreach ($keys as $key) {
                if (isset($firstBy[$key])) {
                    $duplicates++;
                    $sink->add(ReconClass::AdditionDuplicate, (string) $row->asset_number, ['first' => $firstBy[$key]['number'], 'by' => $key[0] === 's' ? 'serial number' : 'description, date and cost'], $id, $matched[$id] ?? null, (int) $row->acquisition_cost_cents, null, null, null, true);

                    break;
                }

                $firstBy[$key] = ['number' => (string) $row->asset_number];
            }
        }

        $finance = DB::table('financial_register_lines')->where('organisation_id', $run->organisation_id)->where('batch_id', $run->financial_batch_id)->whereBetween('acquisition_date', [$start, $end])
            ->selectRaw('count(*) as c, coalesce(sum(cost_cents), 0) as s')->first();

        $glAdditions = null;

        if ($run->ledger_batch_id !== null) {
            $glAdditions = (int) LedgerLine::query()->forOrganisation($run->organisation_id)->where('batch_id', $run->ledger_batch_id)->sum('additions_cents');

            if (abs($registerCost - $glAdditions) > (int) $rules['rollforward_tolerance_cents']) {
                $sink->add(ReconClass::AdditionsTotalDifference, 'Additions '.$start.' to '.$end, ['ledger_additions' => $glAdditions, 'register_additions' => $registerCost, 'financial_register_additions' => (int) ($finance->s ?? 0)], null, null, $registerCost, $glAdditions, null, null, true);
            }
        }

        $counts = $sink->counts();

        return [
            'period' => [$start, $end], 'register_count' => $registerCount, 'register_cents' => $registerCost,
            'finance_count' => (int) ($finance->c ?? 0), 'finance_cents' => (int) ($finance->s ?? 0), 'ledger_cents' => $glAdditions,
            'verified' => $run->verification_project_id !== null ? $verifiedCount : null, 'unverified' => $run->verification_project_id !== null ? $registerCount - $verifiedCount : null,
            'missing_financial_record' => $counts[ReconClass::AdditionNotInFinance->value] ?? 0, 'duplicates' => $duplicates,
            'value_difference_cents' => $glAdditions !== null ? $registerCost - $glAdditions : null,
        ];
    }
}
