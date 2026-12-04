<?php

declare(strict_types=1);

namespace App\Services\Import\Kinds;

use App\Enums\ImportKind;
use App\Models\ImportBatch;
use App\Models\LedgerLine;
use App\Models\User;
use App\Services\Import\Normaliser;
use App\Services\Import\RowOutcome;
use App\Services\Import\ValueRejected;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The fixed-asset accounts of the general ledger, or the fixed-asset note of an annual financial statement: one line per GL account and asset class with the
 * opening balance, the additions, the disposals, the depreciation and the closing balance of the period. Kept as a snapshot for reconciliation (P4); the
 * register is not changed. Disposals and depreciation are the amounts taken OFF (a negative or bracketed figure is read as the amount taken off, so a ledger
 * that shows them as credits imports the same way).
 */
class LedgerHandler implements KindHandler
{
    /** @var array<string, int> */
    private array $seen = [];

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private string $periodEnd = '';

    private string $periodStart = '';

    public function __construct(private readonly ImportKind $kind) {}

    public function fields(): array
    {
        $f = fn (string $label, string $hint, array $aliases = [], bool $required = false) => ['label' => $label, 'required' => $required, 'hint' => $hint, 'aliases' => $aliases];

        return [
            'gl_account' => $f('GL account', 'The general ledger account of the fixed-asset class.', ['gl', 'gl code', 'account', 'ledger account', 'account code'], true),
            'asset_class' => $f('Asset class', 'The class the account holds, for example Computer equipment.', ['class', 'asset category', 'category', 'asset type', 'description'], true),
            'opening' => $f('Opening balance', 'At the start of the period, in rand.', ['opening balance', 'balance b/f', 'brought forward', 'opening carrying amount'], true),
            'additions' => $f('Additions', 'Acquired in the period, in rand.', ['additions for the year', 'acquisitions', 'purchases']),
            'disposals' => $f('Disposals', 'Taken off in the period, in rand. A negative or bracketed figure is read as the amount taken off.', ['disposal', 'disposals and write-offs', 'write-offs', 'transfers out']),
            'depreciation' => $f('Depreciation', 'Charged in the period, in rand. A negative or bracketed figure is read as the amount charged.', ['depreciation charge', 'depreciation for the year', 'amortisation']),
            'closing' => $f('Closing balance', 'At the end of the period, in rand.', ['closing balance', 'balance c/f', 'carried forward', 'closing carrying amount'], true),
            'period' => $f('Period ends', 'Optional. The last day of the period; the date you gave for the file is used when empty.', ['period end', 'period ending', 'as at', 'year end']),
        ];
    }

    public function example(): array
    {
        return ['gl_account' => '2100100', 'asset_class' => 'Computer equipment', 'opening' => '1 200 000.00', 'additions' => '300 000.00', 'disposals' => '50 000.00', 'depreciation' => '250 000.00', 'closing' => '1 200 000.00', 'period' => '31/03/2026'];
    }

    public function begin(ImportBatch $batch): void
    {
        $this->periodEnd = (string) $batch->option('as_at', '');
        $this->periodStart = (string) ($batch->option('period_start') ?: ($this->periodEnd !== '' ? Carbon::parse($this->periodEnd)->subYear()->addDay()->toDateString() : ''));
        $this->buffer = [];
        $this->seen = [];
    }

    public function check(int $row, array $cells): RowOutcome
    {
        $o = new RowOutcome($row);
        $account = Normaliser::text($cells['gl_account'] ?? '');
        $class = Normaliser::text($cells['asset_class'] ?? '');

        if ($account === '' || $class === '') {
            $o->error('missing_key', $account === '' ? 'gl_account' : 'asset_class', 'The GL account and the asset class together are the key of the row, and one is empty.');

            return $o;
        }

        if (mb_strlen($account) > 40 || mb_strlen($class) > 120) {
            $o->error('too_long', mb_strlen($account) > 40 ? 'gl_account' : 'asset_class', 'is too long (account 40, class 120 characters).', mb_strlen($account) > 40 ? $account : $class);

            return $o;
        }

        $key = Normaliser::key($account).'|'.Normaliser::key($class);

        if (isset($this->seen[$key])) {
            $o->error('duplicate_in_file', 'gl_account', 'This account and class were already on row '.$this->seen[$key].' of this file.', $account);
        } else {
            $this->seen[$key] = $row;
        }

        $values = ['gl_account' => $account, 'asset_class' => $class];

        foreach (['opening' => true, 'additions' => false, 'disposals' => false, 'depreciation' => false, 'closing' => true] as $field => $required) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                if ($required) {
                    $o->error('missing_amount', $field, 'The '.str_replace('_', ' ', $field).' balance is empty.');
                } else {
                    $values[$field] = 0;
                }

                continue;
            }

            try {
                $values[$field] = $this->amount($cell, in_array($field, ['disposals', 'depreciation'], true));
            } catch (ValueRejected $e) {
                $o->error('bad_amount', $field, $e->getMessage(), $cell);
            }
        }

        $period = Normaliser::text($cells['period'] ?? '');

        if ($period !== '') {
            try {
                $values['period_end'] = Normaliser::date($period);
            } catch (ValueRejected $e) {
                $o->error('bad_date', 'period', $e->getMessage(), $period);
            }
        }

        if (! $o->failed()) {
            $expected = $values['opening'] + $values['additions'] - $values['disposals'] - $values['depreciation'];

            if ($expected !== $values['closing']) {
                $o->warn('roll_forward', 'closing', 'Opening plus additions less disposals and depreciation is '.number_format($expected / 100, 2, '.', ' ').', not the closing balance. Reconciliation will list this line.', (string) ($cells['closing'] ?? ''));
            }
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
            'organisation_id' => $batch->organisation_id, 'batch_id' => $batch->id, 'source' => $this->kind->value, 'period_end' => $v['period_end'] ?? $this->periodEnd,
            'period_start' => $this->periodStart !== '' ? $this->periodStart : null, 'gl_account' => $v['gl_account'], 'asset_class' => $v['asset_class'],
            'opening_cents' => $v['opening'], 'additions_cents' => $v['additions'], 'disposals_cents' => $v['disposals'], 'depreciation_cents' => $v['depreciation'], 'closing_cents' => $v['closing'],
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

    /**
     * Whole cents. A bracketed or negative figure is accepted for the two columns that are taken off, and read as the amount taken off; elsewhere a negative balance is
     * accepted as it is (a ledger can be overdrawn), so the sign is read here and the digits by the shared amount reader.
     *
     * @throws ValueRejected
     */
    private function amount(string $cell, bool $takenOff): int
    {
        $raw = Normaliser::text($cell);
        $negative = preg_match('/^\(.*\)$/', $raw) === 1 || str_contains($raw, '-') || str_contains($raw, '−');
        $digits = (string) preg_replace('/[()\-−]/u', '', $raw);
        $cents = Normaliser::money($digits);

        return $takenOff ? $cents : ($negative ? -$cents : $cents);
    }

    private function flush(): void
    {
        if ($this->buffer !== []) {
            DB::table((new LedgerLine)->getTable())->insert($this->buffer);
            $this->buffer = [];
        }
    }
}
