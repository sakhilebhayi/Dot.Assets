<?php

declare(strict_types=1);

namespace App\Services\Import\Kinds;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\AssetOwnership;
use App\Enums\AssetStatus;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\Location;
use App\Models\User;
use App\Services\Import\Normaliser;
use App\Services\Import\RefIndex;
use App\Services\Import\RowOutcome;
use App\Services\Import\ValueRejected;
use App\Services\Register\AssetChanges;
use DateTimeInterface;

/**
 * The asset register file. The asset number is the key: a new number creates an asset, a known one updates it (unless the batch is "create only"). A blank cell
 * never clears a value, a column that is not mapped is never touched. A changed department, cost centre, location, custodian or value is a sensitive change in
 * the register; in an import the batch's own approval by a second person stands for the per-asset approval, and every field still leaves a history row and an audit entry.
 */
class AssetRegisterHandler implements KindHandler
{
    /** field => column of the assets table, for the reference fields. */
    private const REFERENCES = ['category' => 'category_id', 'department' => 'department_id', 'cost_centre' => 'cost_centre_id', 'location' => 'location_id', 'custodian' => 'custodian_id'];

    private const MONEY = ['acquisition_cost' => 'acquisition_cost_cents', 'current_value' => 'current_value_cents', 'salvage_value' => 'salvage_value_cents'];

    private const TEXT = [
        'barcode' => 80, 'rfid_tag' => 80, 'serial_number' => 120, 'description' => 255, 'manufacturer' => 120, 'model' => 120, 'financial_reference' => 80,
        'gl_account' => 40, 'supplier' => 160, 'purchase_order' => 80, 'invoice_reference' => 80, 'notes' => 5000,
    ];

    private bool $createOnly = false;

    private AssetLifecycle $defaultLifecycle = AssetLifecycle::InService;

    /** @var list<string> the asset columns this batch's mapping touches (so an unmapped column is never compared or written) */
    private array $columns = [];

    /** @var array<string, array<string, mixed>> lower-case asset number => the existing asset's mapped columns */
    private array $existing = [];

    /** @var array<string, true> */
    private array $ambiguous = [];

    /** @var array<string, int> barcode / rfid key => the asset that holds it */
    private array $barcodes = [];

    /** @var array<string, int> */
    private array $rfids = [];

    /** @var array<string, list<int>> serial key => assets that hold it */
    private array $serials = [];

    /** @var array<string, array<string, int>> kind => key => first row it appeared on, within the file */
    private array $seen = ['number' => [], 'barcode' => [], 'rfid' => [], 'serial' => []];

    /** @var array<string, RefIndex> */
    private array $refs = [];

    /** @var array<int, int|null> cost centre id => its department id */
    private array $costCentreDepartment = [];

    public function fields(): array
    {
        $f = fn (string $label, string $hint, array $aliases = [], bool $required = false) => ['label' => $label, 'required' => $required, 'hint' => $hint, 'aliases' => $aliases];

        return [
            'asset_number' => $f('Asset number', 'Your own number or tag for the asset. It is the key: a known number updates that asset.', ['asset no', 'asset tag', 'tag', 'tag number', 'asset id', 'asset code', 'number'], true),
            'description' => $f('Description', 'What the asset is. Required for a new asset.', ['asset description', 'name', 'item', 'details'], true),
            'barcode' => $f('Barcode', 'The barcode printed on the tag, if it differs from the asset number.', ['bar code']),
            'rfid_tag' => $f('RFID tag', 'The RFID tag identifier.', ['rfid', 'rfid number', 'rfid tag number']),
            'serial_number' => $f('Serial number', 'The maker\'s serial number.', ['serial', 'serial no', 'sn', 's/n']),
            'category' => $f('Category', 'The category code or name.', ['asset category', 'asset class', 'class', 'type']),
            'manufacturer' => $f('Manufacturer', 'Who made it.', ['make', 'brand']),
            'model' => $f('Model', 'The model name or number.', ['model number']),
            'acquisition_date' => $f('Acquisition date', 'When it was bought, day first (31/03/2025) or 2025-03-31.', ['date acquired', 'purchase date', 'date of purchase', 'date bought', 'acquired']),
            'acquisition_cost' => $f('Acquisition cost', 'What it cost, in rand.', ['cost', 'purchase price', 'purchase cost', 'original cost', 'cost price']),
            'current_value' => $f('Current value', 'Its book value now, in rand.', ['carrying value', 'book value', 'net book value', 'nbv', 'value']),
            'depreciation_method' => $f('Depreciation method', 'none or straight line.', ['depreciation', 'depreciation type']),
            'useful_life_months' => $f('Useful life (months)', 'Whole months. Required for straight line.', ['useful life', 'life months', 'life']),
            'salvage_value' => $f('Salvage value', 'What it is worth at the end of its life, in rand.', ['residual value', 'scrap value']),
            'financial_reference' => $f('Financial reference', 'The finance system\'s reference for this asset.', ['fin ref', 'finance reference', 'ledger reference']),
            'gl_account' => $f('GL account', 'The general ledger account.', ['gl', 'gl code', 'ledger account', 'account']),
            'department' => $f('Department', 'The department code or name.', ['dept', 'user unit', 'business unit']),
            'cost_centre' => $f('Cost centre', 'The cost centre code or name.', ['cost center', 'cc', 'costcentre']),
            'location' => $f('Location', 'The location code or name.', ['site', 'room', 'building', 'asset location']),
            'custodian' => $f('Custodian', 'Who looks after it: employee number, e-mail or name.', ['responsible person', 'owner', 'assigned to', 'user', 'employee']),
            'status' => $f('Status', 'active, inactive or missing.', ['asset status']),
            'condition' => $f('Condition', 'new, good, fair, poor or unserviceable.', ['asset condition']),
            'ownership' => $f('Ownership', 'owned, leased or donated.', ['owned or leased']),
            'lifecycle' => $f('Lifecycle', 'Where it is in its life. Used for new assets only.', ['lifecycle state', 'stage']),
            'supplier' => $f('Supplier', 'Who sold it.', ['vendor']),
            'purchase_order' => $f('Purchase order', 'The purchase order number.', ['po', 'po number', 'order number']),
            'invoice_reference' => $f('Invoice reference', 'The supplier invoice number.', ['invoice', 'invoice number']),
            'warranty_expires_on' => $f('Warranty expires', 'The date the warranty ends.', ['warranty', 'warranty end', 'warranty expiry']),
            'notes' => $f('Notes', 'Anything else worth keeping.', ['comments', 'remarks']),
        ];
    }

    public function example(): array
    {
        return [
            'asset_number' => 'A-000123', 'description' => 'Laptop, 14 inch', 'barcode' => '6001234567890', 'serial_number' => 'SN-48213', 'category' => 'IT',
            'manufacturer' => 'Acme', 'model' => 'Book 14', 'acquisition_date' => '31/03/2025', 'acquisition_cost' => '15 999.00', 'current_value' => '12 400.00',
            'depreciation_method' => 'straight_line', 'useful_life_months' => '48', 'department' => 'FIN', 'cost_centre' => 'CC1', 'location' => 'HQ', 'custodian' => 'E1001',
            'status' => 'active', 'condition' => 'good', 'ownership' => 'owned',
        ];
    }

    public function begin(ImportBatch $batch): void
    {
        $this->createOnly = $batch->option('mode') === 'create_only';
        $this->defaultLifecycle = AssetLifecycle::tryFrom((string) $batch->option('lifecycle', 'in_service')) ?? AssetLifecycle::InService;

        $mapped = array_keys($batch->mapping ?? []);
        $this->columns = [];

        foreach ($mapped as $field) {
            if (isset(self::REFERENCES[$field])) {
                $this->columns[] = self::REFERENCES[$field];
            } elseif (isset(self::MONEY[$field])) {
                $this->columns[] = self::MONEY[$field];
            } elseif ($field !== 'asset_number' && $field !== 'lifecycle') {
                $this->columns[] = $field;
            }
        }

        $select = array_values(array_unique(array_merge(['id', 'asset_number', 'barcode', 'rfid_tag', 'serial_number', 'description', 'lifecycle', 'archived_at', 'pending_approval', 'depreciation_method', 'useful_life_months'], $this->columns)));

        foreach (Asset::query()->select($select)->toBase()->cursor() as $row) {
            $row = (array) $row;
            $key = Normaliser::key((string) $row['asset_number']);

            if (isset($this->existing[$key])) {
                $this->ambiguous[$key] = true;
            }

            $this->existing[$key] = $row;

            if (filled($row['barcode'] ?? null)) {
                $this->barcodes[Normaliser::key((string) $row['barcode'])] = (int) $row['id'];
            }

            if (filled($row['rfid_tag'] ?? null)) {
                $this->rfids[Normaliser::key((string) $row['rfid_tag'])] = (int) $row['id'];
            }

            if (filled($row['serial_number'] ?? null)) {
                $this->serials[Normaliser::key((string) $row['serial_number'])][] = (int) $row['id'];
            }
        }

        $this->refs = [
            'category' => RefIndex::build(AssetCategory::query()->select(['id', 'code', 'name', 'archived_at'])->toBase()->cursor(), ['code', 'name']),
            'department' => RefIndex::build(Department::query()->select(['id', 'code', 'name', 'archived_at'])->toBase()->cursor(), ['code', 'name']),
            'cost_centre' => RefIndex::build(CostCentre::query()->select(['id', 'code', 'name', 'archived_at'])->toBase()->cursor(), ['code', 'name']),
            'location' => RefIndex::build(Location::query()->select(['id', 'code', 'name', 'archived_at'])->toBase()->cursor(), ['code', 'name']),
            'custodian' => RefIndex::build(Custodian::query()->select(['id', 'employee_number', 'email', 'name', 'archived_at'])->toBase()->cursor(), ['employee_number', 'email', 'name']),
        ];

        $this->costCentreDepartment = CostCentre::query()->toBase()->pluck('department_id', 'id')->map(fn ($v) => $v === null ? null : (int) $v)->all();
    }

    public function check(int $row, array $cells): RowOutcome
    {
        $o = new RowOutcome($row);
        $values = [];

        $number = Normaliser::text($cells['asset_number'] ?? '');

        if ($number === '') {
            $o->error('missing_asset_number', 'asset_number', 'The asset number is empty. It is the key of the row.');

            return $o;
        }

        if (mb_strlen($number) > 40) {
            $o->error('too_long', 'asset_number', 'The asset number is longer than 40 characters.', $number);

            return $o;
        }

        $key = Normaliser::key($number);
        $values['asset_number'] = $number;

        if (isset($this->seen['number'][$key])) {
            $o->error('duplicate_in_file', 'asset_number', 'The asset number was already used on row '.$this->seen['number'][$key].' of this file.', $number);
        } else {
            $this->seen['number'][$key] = $o->row;
        }

        $existing = $this->existing[$key] ?? null;

        if (isset($this->ambiguous[$key])) {
            $o->error('ambiguous_asset', 'asset_number', 'Two assets already in the register differ only by capital letters in this number. Fix the register first.', $number);
            $existing = null;
        }

        foreach (self::TEXT as $field => $max) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            if ($field === 'notes') {
                $cell = trim((string) ($cells[$field] ?? ''));
            }

            if (mb_strlen($cell) > $max) {
                $o->error('too_long', $field, "is longer than {$max} characters.", $cell);

                continue;
            }

            $values[$field] = $cell;
        }

        $this->checkUnique($o, $values, $existing);

        foreach (self::REFERENCES as $field => $column) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            [$state, $id] = $this->refs[$field]->find($cell);

            if ($state === 'ok') {
                $values[$column] = $id;
            } else {
                $o->error($state.'_reference', $field, match ($state) {
                    'archived' => 'is archived, so assets cannot be placed in it.',
                    'ambiguous' => 'matches more than one row. Use the code instead of the name.',
                    default => 'is not in the structure. Import it first, or correct the spelling.',
                }, $cell);
            }
        }

        foreach (['acquisition_date' => 'acquisition_date', 'warranty_expires_on' => 'warranty_expires_on'] as $field => $column) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            try {
                $values[$column] = Normaliser::date($cell);

                if ($field === 'acquisition_date' && $values[$column] > now()->format('Y-m-d')) {
                    $o->error('future_date', $field, 'is in the future. An asset cannot have been acquired yet.', $cell);
                }
            } catch (ValueRejected $e) {
                $o->error('bad_date', $field, $e->getMessage(), $cell);
            }
        }

        foreach (self::MONEY as $field => $column) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            try {
                $values[$column] = Normaliser::money($cell);
            } catch (ValueRejected $e) {
                $o->error('bad_amount', $field, $e->getMessage(), $cell);
            }
        }

        $this->checkChoices($o, $cells, $values);

        if (isset($values['current_value_cents'], $values['acquisition_cost_cents']) && $values['current_value_cents'] > $values['acquisition_cost_cents']) {
            $o->warn('value_above_cost', 'current_value', 'The current value is higher than the acquisition cost.', (string) ($cells['current_value'] ?? ''));
        }

        if (isset($values['cost_centre_id'], $values['department_id'])) {
            $owner = $this->costCentreDepartment[$values['cost_centre_id']] ?? null;

            if ($owner !== null && $owner !== $values['department_id']) {
                $o->warn('conflicting_values', 'cost_centre', 'The cost centre belongs to a different department than the one on this row.', (string) ($cells['cost_centre'] ?? ''));
            }
        }

        if ($o->failed()) {
            return $o;
        }

        return $existing === null ? $this->forCreate($o, $values, $cells) : $this->forUpdate($o, $values, $existing, $cells);
    }

    public function apply(RowOutcome $outcome, ImportBatch $batch, User $actor, User $approver): ?array
    {
        $source = 'import:'.$batch->id;
        $reason = 'Import batch '.$batch->id.', approved by '.$approver->name;
        $changes = app(AssetChanges::class);

        if ($outcome->action === RowOutcome::CREATE) {
            $asset = $changes->createApproved($actor, $outcome->values, $source, $reason);

            return ['subject_type' => 'asset', 'subject_id' => (int) $asset->getKey(), 'action' => 'created', 'before' => null, 'after' => $this->formatted($outcome->values)];
        }

        if ($outcome->action === RowOutcome::UPDATE && $outcome->existingId !== null) {
            $asset = Asset::query()->whereKey($outcome->existingId)->lockForUpdate()->firstOrFail();
            $changes->updateApproved($actor, $asset, $outcome->values, $source, $reason);

            return ['subject_type' => 'asset', 'subject_id' => (int) $asset->getKey(), 'action' => 'updated', 'before' => $this->formatted($outcome->before), 'after' => $this->formatted($outcome->values)];
        }

        return null;
    }

    public function finish(ImportBatch $batch, User $actor): void {}

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>|null  $existing
     */
    private function checkUnique(RowOutcome $o, array $values, ?array $existing): void
    {
        $self = $existing !== null ? (int) $existing['id'] : null;

        foreach (['barcode' => ['seen' => 'barcode', 'held' => $this->barcodes], 'rfid_tag' => ['seen' => 'rfid', 'held' => $this->rfids]] as $field => $where) {
            if (! isset($values[$field])) {
                continue;
            }

            $key = Normaliser::key($values[$field]);

            if (isset($this->seen[$where['seen']][$key])) {
                $o->error('duplicate_in_file', $field, 'was already used on row '.$this->seen[$where['seen']][$key].' of this file.', $values[$field]);
            } else {
                $this->seen[$where['seen']][$key] = $o->row;
            }

            $holder = $where['held'][$key] ?? null;

            if ($holder !== null && $holder !== $self) {
                $o->error('duplicate_in_register', $field, 'already belongs to a different asset in the register.', $values[$field]);
            }
        }

        if (isset($values['serial_number'])) {
            $key = Normaliser::key($values['serial_number']);

            if (isset($this->seen['serial'][$key])) {
                $o->warn('duplicate_serial', 'serial_number', 'The serial number was already used on row '.$this->seen['serial'][$key].' of this file.', $values['serial_number']);
            } else {
                $this->seen['serial'][$key] = $o->row;
            }

            $others = array_filter($this->serials[$key] ?? [], fn (int $id) => $id !== $self);

            if ($others !== []) {
                $o->warn('duplicate_serial', 'serial_number', 'The serial number is already on another asset in the register.', $values['serial_number']);
            }
        }
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, mixed>  $values
     */
    private function checkChoices(RowOutcome $o, array $cells, array &$values): void
    {
        $choices = [
            'depreciation_method' => ['none' => 'None', 'straight_line' => 'Straight line'],
            'status' => collect(AssetStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all(),
            'condition' => collect(AssetCondition::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all(),
            'ownership' => collect(AssetOwnership::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all(),
        ];

        foreach ($choices as $field => $allowed) {
            $cell = Normaliser::text($cells[$field] ?? '');

            if ($cell === '') {
                continue;
            }

            try {
                $values[$field] = Normaliser::choice($cell, $allowed);
            } catch (ValueRejected $e) {
                $o->error('bad_choice', $field, $e->getMessage(), $cell);
            }
        }

        $life = Normaliser::text($cells['useful_life_months'] ?? '');

        if ($life !== '') {
            try {
                $values['useful_life_months'] = Normaliser::wholeNumber($life, 1, 1200);
            } catch (ValueRejected $e) {
                $o->error('bad_number', 'useful_life_months', $e->getMessage(), $life);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $cells
     */
    private function forCreate(RowOutcome $o, array $values, array $cells): RowOutcome
    {
        if (blank($values['description'] ?? null)) {
            $o->error('missing_description', 'description', 'A new asset needs a description.');

            return $o;
        }

        $method = $values['depreciation_method'] ?? 'none';

        if ($method === 'straight_line' && ! isset($values['useful_life_months'])) {
            $o->error('missing_useful_life', 'useful_life_months', 'Straight line depreciation needs the useful life in months.');

            return $o;
        }

        $lifecycle = $this->defaultLifecycle;
        $cell = Normaliser::text($cells['lifecycle'] ?? '');

        if ($cell !== '') {
            try {
                $allowed = collect(AssetChanges::ENTRY_STATES)->mapWithKeys(fn (AssetLifecycle $c) => [$c->value => $c->label()])->all();
                $lifecycle = AssetLifecycle::from(Normaliser::choice($cell, $allowed));
            } catch (ValueRejected $e) {
                $o->error('bad_choice', 'lifecycle', $e->getMessage(), $cell);

                return $o;
            }
        }

        $o->action = RowOutcome::CREATE;
        $o->values = $values + ['lifecycle' => $lifecycle->value];

        return $o;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $existing
     * @param  array<string, string>  $cells
     */
    private function forUpdate(RowOutcome $o, array $values, array $existing, array $cells): RowOutcome
    {
        $o->existingId = (int) $existing['id'];

        if ($this->createOnly) {
            $o->error('already_exists', 'asset_number', 'is already in the register and this import only creates new assets.', $values['asset_number']);

            return $o;
        }

        if ($existing['archived_at'] !== null || $existing['lifecycle'] === AssetLifecycle::Disposed->value || (bool) $existing['pending_approval']) {
            $o->error('not_editable', 'asset_number', 'is archived, disposed or still waiting for its first approval, so it cannot be updated.', $values['asset_number']);

            return $o;
        }

        if (filled($cells['lifecycle'] ?? null) && Normaliser::key($cells['lifecycle']) !== Normaliser::key(AssetLifecycle::from((string) $existing['lifecycle'])->label()) && Normaliser::key($cells['lifecycle']) !== (string) $existing['lifecycle']) {
            $o->warn('lifecycle_ignored', 'lifecycle', 'The lifecycle of an existing asset moves through its own workflow, so this column was ignored.', $cells['lifecycle']);
        }

        unset($values['asset_number']);

        $method = $values['depreciation_method'] ?? (string) $existing['depreciation_method'];
        $life = $values['useful_life_months'] ?? $existing['useful_life_months'];

        if ($method === 'straight_line' && blank($life)) {
            $o->error('missing_useful_life', 'useful_life_months', 'Straight line depreciation needs the useful life in months.');

            return $o;
        }

        $changed = [];
        $before = [];

        foreach ($values as $field => $value) {
            if ($this->format($existing[$field] ?? null) !== $this->format($value)) {
                $changed[$field] = $value;
                $before[$field] = $existing[$field] ?? null;
            }
        }

        $o->values = $changed;
        $o->before = $before;
        $o->action = $changed === [] ? RowOutcome::UNCHANGED : RowOutcome::UPDATE;

        return $o;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string|null>
     */
    private function formatted(array $values): array
    {
        return array_map(fn ($v) => $this->format($v), $values);
    }

    private function format(mixed $value): ?string
    {
        return match (true) {
            $value === null || $value === '' => null,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? '1' : '0',
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} 00:00:00$/', $value) === 1 => substr($value, 0, 10),
            default => (string) $value,
        };
    }
}
