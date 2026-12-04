<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\AssetLifecycle;
use App\Models\Asset;
use App\Models\MatchLink;
use App\Models\ReconciliationRun;
use App\Services\Import\Normaliser;

/**
 * The register's lookup keys for one run, held as plain maps of key to asset id (a few megabytes for 50,000 assets), so a financial line finds its asset
 * without a query. Only the keys are held; the rest of an asset is read in chunks when two things are compared.
 */
final class AssetIndex
{
    /** @var array<string, int> */
    public array $byNumber = [];

    /** @var array<string, int> */
    public array $byFinancialReference = [];

    /** @var array<string, int> */
    public array $byBarcode = [];

    /** @var array<string, int> */
    public array $byRfid = [];

    /** @var array<string, int> */
    public array $bySerial = [];

    /** @var array<string, list<int>> normalised number => every asset that has it, only when more than one does */
    public array $duplicateNumbers = [];

    /** @var array<string, list<int>> normalised serial => every asset that has it, only when more than one does */
    public array $duplicateSerials = [];

    /** @var array<string, int> a confirmed pair: normalised finance number => asset id */
    public array $links = [];

    public int $count = 0;

    /** @var array<int, string> asset id => its number as the register writes it */
    public array $numbers = [];

    /** The assets a run looks at: the live register, and the disposed ones (archived or not) so a disposal in finance finds its asset. */
    public static function build(ReconciliationRun $run): self
    {
        $index = new self;

        $query = Asset::query()->forOrganisation($run->organisation_id)
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhere('lifecycle', AssetLifecycle::Disposed->value))
            ->when($run->department_id !== null, fn ($q) => $q->where('department_id', $run->department_id))
            ->when($run->cost_centre_id !== null, fn ($q) => $q->where('cost_centre_id', $run->cost_centre_id))
            ->select(['id', 'asset_number', 'barcode', 'rfid_tag', 'serial_number', 'financial_reference'])
            ->orderBy('id')
            ->toBase();

        $numberIds = [];
        $serialIds = [];

        foreach ($query->cursor() as $row) {
            $id = (int) $row->id;
            $index->count++;
            $index->numbers[$id] = (string) $row->asset_number;

            $number = Normaliser::key($row->asset_number);
            $numberIds[$number][] = $id;
            $index->byNumber[$number] ??= $id;

            foreach ([['financial_reference', 'byFinancialReference'], ['barcode', 'byBarcode'], ['rfid_tag', 'byRfid']] as [$column, $map]) {
                $key = Normaliser::key($row->{$column});

                if ($key !== '') {
                    $index->{$map}[$key] ??= $id;
                }
            }

            $serial = Normaliser::key($row->serial_number);

            if ($serial !== '') {
                $serialIds[$serial][] = $id;
                $index->bySerial[$serial] ??= $id;
            }
        }

        foreach ($numberIds as $key => $ids) {
            if (count($ids) > 1) {
                $index->duplicateNumbers[$key] = $ids;
            }
        }

        foreach ($serialIds as $key => $ids) {
            if (count($ids) > 1) {
                $index->duplicateSerials[$key] = $ids;
            }
        }

        foreach (MatchLink::query()->forOrganisation($run->organisation_id)->toBase()->cursor() as $link) {
            if (isset($index->numbers[(int) $link->asset_id])) {
                $index->links[(string) $link->finance_number_key] = (int) $link->asset_id;
            }
        }

        return $index;
    }

    /**
     * Which asset does a finance number belong to, and by which layer?
     *
     * @param  array<string, int|bool>  $rules
     * @return array{0: int, 1: string}|null [asset id, layer]
     */
    public function find(string $financeNumberKey, array $rules): ?array
    {
        if (isset($this->links[$financeNumberKey])) {
            return [$this->links[$financeNumberKey], 'link'];
        }

        $layers = [
            ['match_asset_number', 'byNumber', 'asset_number'], ['match_financial_reference', 'byFinancialReference', 'financial_reference'],
            ['match_barcode', 'byBarcode', 'barcode'], ['match_rfid', 'byRfid', 'rfid'], ['match_serial', 'bySerial', 'serial'],
        ];

        foreach ($layers as [$rule, $map, $name]) {
            if ($rules[$rule] && isset($this->{$map}[$financeNumberKey])) {
                return [$this->{$map}[$financeNumberKey], $name];
            }
        }

        return null;
    }
}
