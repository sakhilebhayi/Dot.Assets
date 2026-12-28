<x-account-layout>
    <x-slot:title>Equipment from Dot.Finance</x-slot:title>
    <x-slot:heading>Equipment from Dot.Finance</x-slot:heading>
    <x-slot:lead>Nothing was registered.</x-slot:lead>

    <div class="rg-page">
        <x-ds.alert tone="cau">{{ $why }}</x-ds.alert>
        <div class="rg-actions">
            <x-ds.button :href="route('assets.create')" icon="plus">Register an asset by hand</x-ds.button>
            <x-ds.button variant="quiet" :href="route('assets.index')">Open the register</x-ds.button>
        </div>
    </div>
</x-account-layout>
