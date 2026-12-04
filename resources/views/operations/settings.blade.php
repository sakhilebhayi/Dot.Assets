<x-account-layout>
    <x-slot:title>Organisation settings</x-slot:title>
    <x-slot:heading>Organisation settings</x-slot:heading>
    <x-slot:lead>Amounts are kept in whole cents. The currency is only what they are called and printed as; nothing is converted when it changes, so set it before the first import.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        <x-ds.panel title="Currency">
            <form method="POST" action="{{ route('operations.settings.save') }}" class="rg-form">
                @csrf @method('PUT')
                <div class="rg-grid">
                    <x-ds.input label="Currency code" name="currency_code" :value="old('currency_code', $team->currency_code)" required maxlength="3" hint="Three letters, for example ZAR." :error="$errors->first('currency_code')" />
                    <x-ds.input label="Symbol printed before an amount" name="currency_symbol" :value="old('currency_symbol', $team->currency_symbol)" required maxlength="4" hint="For example R." :error="$errors->first('currency_symbol')" />
                </div>
                <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
            </form>
        </x-ds.panel>
    </div>
</x-account-layout>
