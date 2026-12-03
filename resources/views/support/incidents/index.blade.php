@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Major incidents</x-slot:title>
    <x-slot:heading>Major incidents</x-slot:heading>
    <x-slot:lead>One event that many calls are about: declared, worked with a log of what was said to whom, resolved, reviewed and closed.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('support.index')">Back to the calls</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        <nav class="rg-tabs" aria-label="Which incidents">
            @foreach (['open' => 'Open', 'finished' => 'Resolved or closed', 'all' => 'All'] as $key => $label)<a href="{{ route('incidents.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>

        @if ($incidents->isEmpty())
            <x-ds.empty-state title="No major incident" icon="alert-triangle">{{ $status === 'open' ? 'Nothing is declared right now.' : 'None match.' }}</x-ds.empty-state>
        @else
            <x-ds.table caption="Major incidents">
                <x-slot:head><tr><th scope="col">Incident</th><th scope="col">Severity</th><th scope="col">State</th><th scope="col" class="is-num">Calls</th><th scope="col">Declared</th></tr></x-slot:head>
                @foreach ($incidents as $i)
                    <tr>
                        <td data-label="Incident"><a href="{{ route('incidents.show', $i) }}">{{ $i->reference }}</a><span class="rg-sub">{{ $i->title }}</span></td>
                        <td data-label="Severity"><x-ds.badge :tone="[1 => 'crit', 2 => 'cau', 3 => 'info'][$i->severity]">Severity {{ $i->severity }}</x-ds.badge></td>
                        <td data-label="State">{{ $i->status->label() }}@if ($i->status === \App\Enums\IncidentStatus::Resolved && ! $i->review_completed_at)<span class="rg-sub">Review not written</span>@endif</td>
                        <td data-label="Calls" class="is-num rg-code">{{ $i->calls_count }}</td>
                        <td data-label="Declared" class="rg-code">{{ $i->declared_at->setTimezone($tz)->format('j M Y, H:i') }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$incidents" />
        @endif

        @if ($canManage)
            <x-ds.panel title="Declare a major incident">
                <form method="POST" action="{{ route('incidents.store') }}" class="rg-form">
                    @csrf
                    @error('incident')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
                    <div class="rg-grid">
                        <div class="rg-span"><x-ds.input label="Title" name="title" :value="old('title')" required maxlength="200" /></div>
                        <x-ds.select label="Severity" name="severity" :options="['1' => '1: the service is down for many', '2' => '2: a service is badly degraded', '3' => '3: limited impact']" :selected="old('severity', '2')" required />
                        <x-ds.input label="Calls already logged about it" name="calls" :value="old('calls')" hint="References such as CALL-000012, separated by commas. Incident calls only." />
                        <div class="rg-span"><x-ds.textarea label="What is known so far" name="summary" :value="old('summary')" rows="3" maxlength="5000" /></div>
                        <div class="rg-span"><x-ds.textarea label="Who and what is affected" name="impact" :value="old('impact')" rows="2" maxlength="2000" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="alert-triangle">Declare it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
