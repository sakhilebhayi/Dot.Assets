<x-account-layout>
    <x-slot:title>{{ $project->exists ? 'Change the project' : 'New verification project' }}</x-slot:title>
    <x-slot:heading>{{ $project->exists ? 'Change the project' : 'New verification project' }}</x-slot:heading>
    <x-slot:lead>Say what is being checked and when. Leave a scope empty to cover the whole register. Once the project is running, its scope and dates are fixed.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="$project->exists ? route('verification.show', $project) : route('verification.index')">Back</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @error('project')<x-ds.alert tone="crit">{{ $message }}</x-ds.alert>@enderror
        <form method="POST" action="{{ $project->exists ? route('verification.update', $project) : route('verification.store') }}" class="rg-form">
            @csrf
            @if ($project->exists) @method('PUT') @endif
            <x-ds.panel title="The project">
                <div class="rg-grid">
                    <x-ds.input label="Name" name="name" :value="old('name', $project->name)" required maxlength="160" hint="For example: Head office, floor 2, year-end count." />
                    <x-ds.textarea label="What the verifiers should know" name="description" :value="old('description', $project->description)" maxlength="2000" />
                    <x-ds.input label="First day" name="period_start" type="date" :value="old('period_start', $project->period_start?->toDateString())" required />
                    <x-ds.input label="Last day" name="period_end" type="date" :value="old('period_end', $project->period_end?->toDateString())" required />
                </div>
            </x-ds.panel>
            <x-ds.panel title="What it covers">
                <div class="rg-grid">
                    <x-ds.select label="Department" name="department_id" placeholder="Any department" :options="$options['departments']" :selected="old('department_id', $project->department_id)" />
                    <x-ds.select label="Cost centre" name="cost_centre_id" placeholder="Any cost centre" :options="$options['costCentres']" :selected="old('cost_centre_id', $project->cost_centre_id)" />
                    <x-ds.select label="Location" name="location_id" placeholder="Anywhere" :options="$options['locations']" :selected="old('location_id', $project->location_id)" hint="A place covers everything inside it." />
                </div>
                <p class="ds-muted">Archived, retired and disposed assets are never part of a project.</p>
            </x-ds.panel>
            <div class="rg-actions"><x-ds.button type="submit" icon="check">{{ $project->exists ? 'Save' : 'Save the draft' }}</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
