<x-account-layout>
    <x-slot:title>Releases</x-slot:title>
    <x-slot:heading>Releases</x-slot:heading>
    <x-slot:lead>Approved changes go live together, only after the user tests have passed and different people have signed the testing off and approved the deployment.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="calendar" :href="route('releases.calendar')">Calendar</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        <nav class="rg-tabs" aria-label="Which releases">
            @foreach (['open' => 'Open', 'finished' => 'Deployed or cancelled', 'all' => 'All'] as $key => $label)<a href="{{ route('releases.index', ['show' => $key]) }}" @if ($show === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>

        @if ($releases->isEmpty())
            <x-ds.empty-state title="No release here" icon="package-check">Plan a release to bundle approved changes with the tests that prove they work.</x-ds.empty-state>
        @else
            <x-ds.table caption="Releases">
                <x-slot:head><tr><th scope="col">Release</th><th scope="col">State</th><th scope="col">Planned for</th><th scope="col" class="is-num">Changes</th><th scope="col" class="is-num">Tests</th><th scope="col">Manager</th></tr></x-slot:head>
                @foreach ($releases as $r)
                    <tr>
                        <td data-label="Release"><a href="{{ route('releases.show', $r) }}">{{ $r->reference }}</a><span class="rg-sub">{{ $r->name }}@if ($r->version) {{ $r->version }}@endif</span></td>
                        <td data-label="State"><x-ds.badge :tone="$r->status->value === 'deployed' ? 'pos' : ($r->status->value === 'cancelled' ? 'crit' : 'info')">{{ $r->status->label() }}</x-ds.badge></td>
                        <td data-label="Planned for" class="rg-code">{{ $r->planned_on?->format('j M Y') ?? 'Not set' }}</td>
                        <td data-label="Changes" class="is-num rg-code">{{ $r->changes_count }}</td>
                        <td data-label="Tests" class="is-num rg-code">{{ $r->cases_count }}</td>
                        <td data-label="Manager">{{ $r->manager?->name }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$releases" />
        @endif

        @if ($canManage)
            <x-ds.panel title="Plan a release">
                <form method="POST" action="{{ route('releases.store') }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.input label="Name" name="name" :value="old('name')" required maxlength="160" />
                        <x-ds.input label="Version" name="version" :value="old('version')" maxlength="40" />
                        <x-ds.input label="Planned for" name="planned_on" type="date" :value="old('planned_on')" />
                        <div class="rg-span"><x-ds.textarea label="What it brings" name="description" :value="old('description')" rows="3" maxlength="5000" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Plan it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
