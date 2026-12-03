<x-account-layout>
    <x-slot:title>Dispose of an asset</x-slot:title>
    <x-slot:heading>Dispose of an asset</x-slot:heading>
    <x-slot:lead>@if ($needsFinance)Two other people have to approve it, one for the asset side and one for finance, before it is carried out.@else Someone else has to approve it before it is carried out.@endif</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('disposals.index')">Back to the disposals</x-ds.button></x-slot:actions>

    <div class="rg-page">
        <form method="POST" action="{{ route('disposals.store') }}" class="rg-form">
            @csrf
            <div class="rg-grid">
                <x-ds.input label="Asset number or barcode" name="asset" required :value="old('asset', $asset?->asset_number)" autocomplete="off" hint="One asset at a time, so each disposal has its own approval and its own gain or loss." />
                <x-ds.select label="Method" name="method" :options="collect($methods)->mapWithKeys(fn ($m) => [$m->value => $m->label()])->all()" :selected="old('method', 'scrap')" required />
                <x-ds.input label="Date" name="disposal_on" type="date" required :value="old('disposal_on', now()->toDateString())" />
                <x-ds.input label="Proceeds (rand)" name="proceeds" inputmode="decimal" :value="old('proceeds')" hint="Only for a sale, an auction or a trade-in. Leave empty when nothing is received." />
            </div>
            <x-ds.input label="Buyer or recipient" name="recipient" maxlength="160" :value="old('recipient')" hint="Needed for a sale, an auction, a trade-in, a donation and a transfer out." />
            <x-ds.textarea label="Why" name="reason" rows="3" maxlength="500" required :value="old('reason')" hint="Kept with the request and with the change to the asset." />
            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Request the disposal</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
