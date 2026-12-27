<?php

declare(strict_types=1);

namespace App\Services\Import\Kinds;

use App\Models\Asset;
use App\Models\FinancialRegisterLine;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Import\Normaliser;
use App\Services\Import\RowOutcome;
use App\Services\Import\ValueRejected;
use Illuminate\Support\Facades\DB;

/**
 * The fixed-asset register of the finance system, as at a date: one line per asset number with cost, accumulated depreciation, carrying value, GL account and
 * cost centre. It does NOT change the asset register: it is kept as its own snapshot so reconciliation (P4) can set the two side by side, and so the
 * data-quality score can say how many assets the finance register agrees with. A number that is not in the asset register is a warning, not an error: that
 * difference is exactly what reconciliation is for.
 */
class FinancialRegisterHandler implements KindHandler
{
    /** @var array<string, int> */
    private array $seen = [];

    /** @var array<string, true> lower-case asset numbers in the asset register */
    private array $known = [];

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private string $asAt = '';

    public function fields(): array
    {
        $f = fn (string $label, string $hint, array $aliases = [], bool $required = false) => ['label' => $label, 'required' => $required, 'hint' => $hint, 'aliases' => $aliases];

        return [
            'asset_number' => $f('Asset number', 'The number the finance system uses; it must match the asset register to reconcile.', ['asset no', 'asset code', 'asset id', 'tag', 'fixed asset number', 'number'], true),
            'cost' => $f('Cost', 'The cost on the finance register, in rand.', ['acquisition cost', 'original cost', 'gross carrying amount', 'gross value'], true),
            'accumulated_depreciation' => $f('Accumulated depreciation', 'In rand.', ['acc dep', 'accumulated dep', 'accumulated depreciation amount', 'depreciation to date']),
            'carrying_value' => $f('Carrying value', 'In rand. When missing it is worked out as cost less accumulated depreciation.', ['net book value', 'nbv', 'book value', 'closing value']),
            'description' => $f('Description', 'The finance system\'s description.', ['asset description', 'name']),
            'acquisition_date' => $f('Acquisition date', 'Day first or 2025-03-31.', ['date acquired', 'purchase date', 'capitalisation date']),
            'gl_account' => $f('GL account', 'The general ledger account.', ['gl', 'gl code', 'account', 'ledger account']),
            'cost_centre' => $f('Cost centre', 'The cost centre code on the finance register.', ['cost center', 'cc', 'cost centre code']),
            'disposed' => $f('Disposed', 'yes or no. Disposed assets are kept but flagged.', ['disposal', 'is disposed', 'status']),
        ];
    }

    public function example(): array
    {
        return ['asset_number' => 'A-000123', 'cost' => '15 999.00', 'accumulated_depreciation' => '3 599.00', 'carrying_value' => '12 400.00', 'description' => 'Laptop, 14 inch', 'acquisition_date' => '31/03/2025', 'gl_account' => '2100100', 'cost_centre' => 'CC1', 'disposed' => 'no'];
    }

    public function begin(ImportBatch $batch): void
    {
        $this->asAt = (string) $batch->option('as_at', '');
        $this->buffer = [];

        foreach (Asset::query()->select(['asset_number'])->toBase()->cursor() as $row) {
            $this->known[Normaliser::key((string) $row->asset_number)] = true;
        }
    }

    public function check(int $row, array $cells): RowOutcome
    {
        $o = new RowOutcome($row);
        $number = Normaliser::text($cells['asset_number'] ?? '');
        $values = [];

        if ($number === '') {
            $o->error('missing_asset_number', 'asset_number', 'The asset number is empty. It is the key of the row.');

            return $o;
        }

        if (mb_strlen($number) > 40) {
            $o->error('too_long', 'asset_number', 'The asset number is longer than 40 characters.', $number);

            return $o;
        }

        $values['asset_number'] = $number;
        $key = Normaliser::key($number);

        if (isset($this->seen[$key])) {
            $o->error('duplicate_in_file', 'asset_number', 'The asset number was already used on row '.$this->seen[$key].' of this file.', $number);
        } else {
            $this->seen[$key] = $row;
        }

        $money = [];

        foreach (['cost' => 'cost_cents', 'accumulated_depreciation' => 'accumulated_depreciation_cents', 'carrying_value' => 'carrying_value_cents'] as $field => $column) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            try {
                $money[$column] = Normaliser::money($cell);
            } catch (ValueRejected $e) {
                $o->error('bad_amount', $field, $e->getMessage(), $cell);
            }
        }

        if (! isset($money['cost_cents']) && ! $o->failed()) {
            $o->error('missing_cost', 'cost', 'The cost is empty.');
        }

        if (isset($money['cost_cents'])) {
            $accumulated = $money['accumulated_depreciation_cents'] ?? 0;
            $expected = $money['cost_cents'] - $accumulated;

            if (isset($money['carrying_value_cents']) && $money['carrying_value_cents'] !== $expected) {
                $o->warn('arithmetic', 'carrying_value', 'The carrying value is not the cost less the accumulated depreciation.', (string) ($cells['carrying_value'] ?? ''));
            }

            $values += [
                'cost_cents' => $money['cost_cents'], 'accumulated_depreciation_cents' => $accumulated,
                'carrying_value_cents' => $money['carrying_value_cents'] ?? $expected,
            ];
        }

        $date = Normaliser::text($cells['acquisition_date'] ?? '');

        if ($date !== '') {
            try {
                $values['acquisition_date'] = Normaliser::date($date);
            } catch (ValueRejected $e) {
                $o->error('bad_date', 'acquisition_date', $e->getMessage(), $date);
            }
        }

        foreach (['description' => 255, 'gl_account' => 40, 'cost_centre' => 32] as $field => $max) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            if (mb_strlen($cell) > $max) {
                $o->error('too_long', $field, "is longer than {$max} characters.", $cell);
            } else {
                $values[$field === 'cost_centre' ? 'cost_centre_code' : $field] = $cell;
            }
        }

        try {
            $values['disposed'] = Normaliser::yesNo((string) ($cells['disposed'] ?? ''));
        } catch (ValueRejected $e) {
            $o->error('bad_choice', 'disposed', $e->getMessage(), (string) ($cells['disposed'] ?? ''));
        }

        if (! isset($this->known[$key])) {
            $o->warn('not_in_register', 'asset_number', 'is not in the asset register. Reconciliation will list it as missing from the register.', $number);
        }

        if ($o->failed()) {
            return $o;
        }

        $o->action = RowOutcome::CREATE;
        $o->values = $values;

        return $o;
    }

    public function apply(RowOutcome $outcome, ImportBatch $batch, User $actor, User $approver): ?array
    {
        $v = $outcome->values;

        $this->buffer[] = [
            'organisation_id' => $batch->organisation_id, 'batch_id' => $batch->id, 'as_at' => $this->asAt, 'asset_number' => $v['asset_number'],
            'description' => $v['description'] ?? null, 'acquisition_date' => $v['acquisition_date'] ?? null, 'cost_cents' => $v['cost_cents'],
            'accumulated_depreciation_cents' => $v['accumulated_depreciation_cents'], 'carrying_value_cents' => $v['carrying_value_cents'],
            'gl_account' => $v['gl_account'] ?? null, 'cost_centre_code' => $v['cost_centre_code'] ?? null, 'disposed' => (bool) ($v['disposed'] ?? false),
        ];

        if (count($this->buffer) >= 500) {
            $this->flush();
        }

        return null;
    }

    public function finish(ImportBatch $batch, User $actor): void
    {
        $this->flush();
    }

    private function flush(): void
    {
        if ($this->buffer !== []) {
            DB::table((new FinancialRegisterLine)->getTable())->insert($this->buffer);
            $this->buffer = [];
        }
    }
}
