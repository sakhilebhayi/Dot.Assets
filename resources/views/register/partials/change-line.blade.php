@php
    $labels = ['asset_number' => 'Asset number', 'barcode' => 'Barcode', 'rfid_tag' => 'RFID tag', 'serial_number' => 'Serial number', 'description' => 'Description', 'category_id' => 'Category',
        'manufacturer' => 'Manufacturer', 'model' => 'Model', 'acquisition_date' => 'Acquisition date', 'acquisition_cost_cents' => 'Acquisition cost', 'current_value_cents' => 'Current value',
        'depreciation_method' => 'Depreciation', 'useful_life_months' => 'Useful life (months)', 'salvage_value_cents' => 'Salvage value', 'financial_reference' => 'Financial reference',
        'gl_account' => 'GL account', 'department_id' => 'Department', 'cost_centre_id' => 'Cost centre', 'location_id' => 'Location', 'custodian_id' => 'Custodian', 'status' => 'Status',
        'condition' => 'Condition', 'ownership' => 'Ownership', 'supplier' => 'Supplier', 'purchase_order' => 'Purchase order', 'invoice_reference' => 'Invoice reference',
        'warranty_expires_on' => 'Warranty ends', 'notes' => 'Notes', 'lifecycle' => 'Lifecycle', 'pending_approval' => 'Awaiting approval', 'archived_at' => 'Archived'];
    $moneyFields = ['acquisition_cost_cents', 'current_value_cents', 'salvage_value_cents'];
    $names = $names ?? [];
    $show = function (string $field, ?string $value) use ($moneyFields, $names) {
        if ($value === null || $value === '') { return 'empty'; }
        if (in_array($field, $moneyFields, true)) { return \App\Support\Cents::format((int) $value); }
        if ($field === 'pending_approval') { return $value === '1' ? 'yes' : 'no'; }
        if (in_array($field, ['status', 'condition', 'ownership', 'lifecycle'], true)) { return ucfirst(str_replace('_', ' ', $value)); }
        if (in_array($field, ['category_id', 'department_id', 'cost_centre_id', 'location_id', 'custodian_id'], true)) { return $names[$field][(int) $value] ?? 'no. '.$value; }
        return mb_strimwidth($value, 0, 80, '...');
    };
@endphp
<span class="rg-history__what">{{ $labels[$field] ?? $field }}</span>:
<span class="rg-from">{{ $show($field, $previous) }}</span> <span class="ds-visually-hidden">changed to</span><span aria-hidden="true">to</span> <span class="rg-to">{{ $show($field, $new) }}</span>
