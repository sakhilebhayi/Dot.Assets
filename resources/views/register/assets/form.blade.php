@php
    $editing = $asset->exists;
    $delivery = $delivery ?? null; // set when the details came from a delivered order in Dot.Finance (AssetFromFinanceController)
    $enum = fn (array $cases) => collect($cases)->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
    $none = fn (array $map) => ['' => 'None'] + $map;
    $v = fn (string $field, $default = null) => old($field, $asset->{$field} instanceof \BackedEnum ? $asset->{$field}->value : ($asset->{$field} instanceof \DateTimeInterface ? $asset->{$field}->format('Y-m-d') : ($asset->{$field} ?? $default)));
    $money = fn (string $input, string $column) => old($input, $editing || $asset->{$column} ? \App\Support\Cents::plain($asset->{$column}) : '');
@endphp
<x-account-layout>
    <x-slot:title>{{ $editing ? 'Edit '.$asset->asset_number : 'Register an asset' }}</x-slot:title>
    <x-slot:heading>{{ $editing ? 'Edit '.$asset->asset_number : 'Register an asset' }}</x-slot:heading>
    <x-slot:lead>{{ $editing ? 'Changes to the department, cost centre, location, custodian or a financial value are held until someone else approves them.' : 'The asset is saved straight away and waits for someone else to approve it before it counts.' }}</x-slot:lead>

    <div class="rg-page">
        @if ($errors->any())
            <x-ds.alert tone="crit" title="Check the highlighted fields">{{ $errors->first() }}</x-ds.alert>
        @endif

        @if ($delivery)
            <x-ds.alert title="{{ $delivery['delivered'] === 1 ? 'From Dot.Finance' : 'From Dot.Finance: '.$delivery['unit'].' of '.$delivery['delivered'].' delivered' }}">The details below came from order {{ $delivery['order'] }}. Check them, and add the serial number, where it is and who has it.</x-ds.alert>
        @endif

        <form method="POST" action="{{ $editing ? route('assets.update', $asset) : ($delivery ? route('assets.from-finance.store', $delivery['uuid']) : route('assets.store')) }}" class="rg-form">
            @csrf
            @if ($delivery)<input type="hidden" name="company" value="{{ $delivery['company'] }}"><input type="hidden" name="unit" value="{{ $delivery['unit'] }}">@endif
            @if ($editing) @method('PUT') @endif

            <x-ds.panel>
                <fieldset>
                    <legend>What it is</legend>
                    <div class="rg-grid">
                        <div class="rg-span"><x-ds.input label="Description" name="description" required :value="$v('description')" /></div>
                        <x-ds.input label="Asset number" name="asset_number" :value="$v('asset_number')" hint="Leave empty to give it the next number." />
                        <x-ds.input label="Barcode" name="barcode" :value="$v('barcode')" />
                        <x-ds.input label="RFID tag" name="rfid_tag" :value="$v('rfid_tag')" />
                        <x-ds.input label="Serial number" name="serial_number" :value="$v('serial_number')" />
                        <x-ds.select label="Category" name="category_id" :options="$none($options['categories'])" :selected="$v('category_id', '')" />
                        <x-ds.input label="Manufacturer" name="manufacturer" :value="$v('manufacturer')" />
                        <x-ds.input label="Model" name="model" :value="$v('model')" />
                    </div>
                </fieldset>
            </x-ds.panel>

            <x-ds.panel>
                <fieldset>
                    <legend>Where it is and who has it</legend>
                    <div class="rg-grid">
                        <x-ds.select label="Department" name="department_id" :options="$none($options['departments'])" :selected="$v('department_id', '')" />
                        <x-ds.select label="Cost centre" name="cost_centre_id" :options="$none($options['costCentres'])" :selected="$v('cost_centre_id', '')" />
                        <x-ds.select label="Location" name="location_id" :options="$none($options['locations'])" :selected="$v('location_id', '')" />
                        <x-ds.select label="Custodian" name="custodian_id" :options="$none($options['custodians'])" :selected="$v('custodian_id', '')" />
                    </div>
                </fieldset>
            </x-ds.panel>

            <x-ds.panel>
                <fieldset>
                    <legend>What it cost and what it is worth</legend>
                    <div class="rg-grid">
                        <x-ds.input label="Acquisition date" name="acquisition_date" type="date" :value="$v('acquisition_date')" />
                        <x-ds.input label="Acquisition cost" name="acquisition_cost" inputmode="decimal" :value="$money('acquisition_cost', 'acquisition_cost_cents')" :hint="$delivery && $delivery['priced'] ? 'The price on the order, '.($delivery['price_includes_vat'] ? 'with' : 'without').' VAT. Change it if the bill is different.' : 'In rands, for example 12500.00.'" />
                        <x-ds.input label="Current value" name="current_value" inputmode="decimal" :value="$money('current_value', 'current_value_cents')" />
                        <x-ds.select label="Depreciation" name="depreciation_method" :options="['none' => 'None', 'straight_line' => 'Straight line']" :selected="$v('depreciation_method', 'none')" />
                        <x-ds.input label="Useful life in months" name="useful_life_months" type="number" :value="$v('useful_life_months')" :hint="$editing ? 'Needed for straight-line depreciation.' : 'Needed for straight-line depreciation. Left empty, the asset takes its category\'s useful life.'" />
                        <x-ds.input label="Salvage value" name="salvage_value" inputmode="decimal" :value="$money('salvage_value', 'salvage_value_cents')" />
                        <x-ds.input label="Financial system reference" name="financial_reference" :value="$v('financial_reference')" />
                        <x-ds.input label="GL account" name="gl_account" :value="$v('gl_account')" />
                        <x-ds.input label="Supplier" name="supplier" :value="$v('supplier')" />
                        <x-ds.input label="Purchase order" name="purchase_order" :value="$v('purchase_order')" />
                        <x-ds.input label="Invoice reference" name="invoice_reference" :value="$v('invoice_reference')" />
                        <x-ds.input label="Warranty ends" name="warranty_expires_on" type="date" :value="$v('warranty_expires_on')" />
                    </div>
                </fieldset>
            </x-ds.panel>

            <x-ds.panel>
                <fieldset>
                    <legend>State</legend>
                    <div class="rg-grid">
                        @if (! $editing)
                            <x-ds.select label="Lifecycle stage" name="lifecycle" :options="collect($entryStates)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :selected="old('lifecycle', $delivery ? 'received' : 'planned')" hint="An asset already in use enters as In service. Retiring and disposing are done later, with approval." />
                        @endif
                        <x-ds.select label="Status" name="status" :options="$enum($options['statuses'])" :selected="$v('status', 'active')" />
                        <x-ds.select label="Condition" name="condition" :options="$enum($options['conditions'])" :selected="$v('condition', 'good')" />
                        <x-ds.select label="Ownership" name="ownership" :options="$enum($options['ownerships'])" :selected="$v('ownership', 'owned')" />
                        <div class="rg-span"><x-ds.textarea label="Notes" name="notes" rows="3" :value="$v('notes')" /></div>
                    </div>
                </fieldset>
            </x-ds.panel>

            @if ($editing)
                <x-ds.panel>
                    <x-ds.input label="Why are you changing it?" name="reason" :value="old('reason')" hint="Required when the department, cost centre, location, custodian or a financial value changes. It is kept with the change." />
                </x-ds.panel>
            @endif

            <div class="rg-actions">
                <x-ds.button type="submit" icon="check">{{ $editing ? 'Save changes' : 'Register the asset' }}</x-ds.button>
                <x-ds.button variant="quiet" :href="$editing ? route('assets.show', $asset) : route('assets.index')">Cancel</x-ds.button>
            </div>
        </form>
    </div>
</x-account-layout>
