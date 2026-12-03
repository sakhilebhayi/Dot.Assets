<x-account-layout>
    <x-slot:title>Log a call</x-slot:title>
    <x-slot:heading>Log a call</x-slot:heading>
    <x-slot:lead>Say what is wrong and how much it matters. The priority is worked out from your answers and decides how fast the desk must respond and fix it.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('support.index')">Back to the calls</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @error('call')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <form method="POST" action="{{ route('support.store') }}" class="rg-form">
            @csrf
            <div class="rg-grid">
                <x-ds.select label="What is it?" name="kind" :options="collect($kinds)->mapWithKeys(fn ($k) => [$k->value => $k->label()])->all()" :selected="old('kind', 'incident')" required hint="An incident is something broken. A service request asks for something. A maintenance request asks for a repair or upkeep." />
                <x-ds.select label="Category" name="category" :options="collect($categories)->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()" :selected="old('category', 'other')" required />
                <div class="rg-span"><x-ds.input label="Short title" name="title" :value="old('title')" required maxlength="200" /></div>
                <div class="rg-span"><x-ds.textarea label="What is happening?" name="description" :value="old('description')" required rows="6" hint="What you did, what you expected, what happened instead, and any message you saw." /></div>
                <x-ds.select label="How many people does it affect?" name="impact" :options="['1' => 'Many people, or the whole organisation', '2' => 'A department or a team', '3' => 'Only me']" :selected="old('impact', '3')" required />
                <x-ds.select label="How urgent is it?" name="urgency" :options="['1' => 'Work has stopped', '2' => 'Work is slowed down', '3' => 'It can wait']" :selected="old('urgency', '2')" required />
                <x-ds.select label="Department" name="department_id" :options="['' => 'Not sure'] + $departments" :selected="old('department_id', '')" />
                <x-ds.select label="Where" name="location_id" :options="['' => 'Not sure'] + $locations" :selected="old('location_id', '')" />
                <div class="rg-span"><x-ds.textarea label="Assets involved" name="assets" :value="old('assets', $numbers)" rows="3" hint="Asset numbers or barcodes, one per line. Only assets you can see can be named. Leave empty if none." /></div>
            </div>
            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Log the call</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
