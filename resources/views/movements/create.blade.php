<x-account-layout>
    <x-slot:title>Move assets</x-slot:title>
    <x-slot:heading>Move assets</x-slot:heading>
    <x-slot:lead>Say which assets and where they are going. Someone else approves it; nothing changes in the register until the assets are scanned at the other end.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('movements.index')">Back to the movements</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @error('problems')<x-ds.alert tone="crit" title="Some assets cannot be moved">@foreach ($errors->get('problems') as $line)<span class="rg-sub">{{ $line }}</span>@endforeach</x-ds.alert>@enderror
        <form method="POST" action="{{ route('movements.store') }}" class="rg-form">
            @csrf
            <x-ds.textarea label="Assets" name="assets" rows="5" required :value="$numbers" hint="Asset numbers or barcodes, one on each line or separated by commas. Up to {{ $max }}." />
            <fieldset>
                <legend>Where they are going</legend>
                <p class="rg-sub">Fill in what changes. What you leave empty stays as it is.</p>
                <div class="rg-grid">
                    <x-ds.select label="Department" name="to_department_id" :options="$options['departments']" placeholder="No change" :selected="old('to_department_id')" />
                    <x-ds.select label="Cost centre" name="to_cost_centre_id" :options="$options['costCentres']" placeholder="No change" :selected="old('to_cost_centre_id')" />
                    <x-ds.select label="Location" name="to_location_id" :options="$options['locations']" placeholder="No change" :selected="old('to_location_id')" />
                    <x-ds.select label="Custodian" name="to_custodian_id" :options="$options['custodians']" placeholder="No change" :selected="old('to_custodian_id')" hint="The person who signs in and is named here is the one who confirms it arrived." />
                </div>
            </fieldset>
            <div class="rg-grid">
                <x-ds.input label="Leaves on" name="planned_on" type="date" required :value="old('planned_on', now()->toDateString())" />
                <x-ds.input label="Expected to arrive on" name="expected_arrival_on" type="date" :value="old('expected_arrival_on')" hint="Can be set when it is sent off. A movement past this day is flagged." />
            </div>
            <x-ds.textarea label="Why" name="reason" rows="3" maxlength="500" required :value="old('reason')" hint="Kept with the request and with every change it makes." />
            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Request the move</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
