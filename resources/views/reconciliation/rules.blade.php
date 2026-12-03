<x-account-layout>
    <x-slot:title>Matching rules</x-slot:title>
    <x-slot:heading>Matching rules</x-slot:heading>
    <x-slot:lead>How the register and the financial register are matched, and how far apart two amounts may be before they count as a difference. A run keeps a copy of the rules it was made with, so changing them never rewrites an earlier run.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('reconciliation.index')">Reconciliation</x-ds.button></x-slot:actions>

    <div class="rg-page">
        <form method="POST" action="{{ route('reconciliation.rules.update') }}" class="rg-form">
            @csrf
            @method('PUT')

            <x-ds.panel title="Which numbers identify the same asset">
                <p class="ds-muted">A financial line looks for its asset in this order. Switch off a way of matching that does not fit how your finance system numbers things.</p>
                <div class="rg-grid">
                    @foreach (['match_asset_number' => 'The asset number', 'match_financial_reference' => 'The financial reference on the asset', 'match_barcode' => 'The barcode', 'match_rfid' => 'The RFID tag', 'match_serial' => 'The serial number'] as $name => $label)
                        <x-ds.checkbox :name="$name" value="1" :label="$label" :checked="(bool) $rules[$name]" :id="$name" />
                    @endforeach
                </div>
            </x-ds.panel>

            <x-ds.panel title="Possible matches">
                <p class="ds-muted">What is left after those layers is scored from 0 to 100 on description, cost, acquisition date and cost centre. A possible match is only ever a case for a person to confirm.</p>
                <div class="rg-grid">
                    <x-ds.checkbox name="match_fuzzy" value="1" label="Look for possible matches" :checked="(bool) $rules['match_fuzzy']" id="match_fuzzy" />
                    <x-ds.input label="Possible from" name="possible_threshold" type="number" min="1" max="100" :value="old('possible_threshold', $rules['possible_threshold'])" hint="Scores from here up are listed as a possible match." />
                    <x-ds.input label="High confidence from" name="high_threshold" type="number" min="1" max="100" :value="old('high_threshold', $rules['high_threshold'])" hint="Shown as high confidence." />
                    <x-ds.input label="Link without a person from" name="auto_link_threshold" type="number" min="0" max="100" :value="old('auto_link_threshold', $rules['auto_link_threshold'])" hint="0 means never, which is the safe choice." />
                </div>
            </x-ds.panel>

            <x-ds.panel title="Tolerances">
                <p class="ds-muted">Two amounts agree when they differ by no more than the larger of the fixed amount and the percentage of the larger one. Amounts are in cents; percentages in hundredths of a percent (100 is 1%).</p>
                <div class="rg-grid">
                    <x-ds.input label="Cost: cents" name="cost_tolerance_cents" type="number" min="0" :value="old('cost_tolerance_cents', $rules['cost_tolerance_cents'])" />
                    <x-ds.input label="Cost: percent (hundredths)" name="cost_tolerance_bp" type="number" min="0" max="10000" :value="old('cost_tolerance_bp', $rules['cost_tolerance_bp'])" />
                    <x-ds.input label="Carrying value: cents" name="value_tolerance_cents" type="number" min="0" :value="old('value_tolerance_cents', $rules['value_tolerance_cents'])" />
                    <x-ds.input label="Carrying value: percent (hundredths)" name="value_tolerance_bp" type="number" min="0" max="10000" :value="old('value_tolerance_bp', $rules['value_tolerance_bp'])" />
                    <x-ds.input label="Acquisition date: days" name="date_tolerance_days" type="number" min="0" :value="old('date_tolerance_days', $rules['date_tolerance_days'])" />
                    <x-ds.input label="Ledger roll-forward: cents" name="rollforward_tolerance_cents" type="number" min="0" :value="old('rollforward_tolerance_cents', $rules['rollforward_tolerance_cents'])" />
                    <x-ds.input label="Days to resolve a case" name="due_days" type="number" min="0" :value="old('due_days', $rules['due_days'])" hint="The due date a new case gets." />
                </div>
            </x-ds.panel>

            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the rules</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
