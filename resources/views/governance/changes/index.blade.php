@php($tone = fn ($s) => match ($s->value) { 'approved', 'closed', 'reviewed', 'implemented' => 'pos', 'rejected', 'cancelled' => 'crit', 'submitted', 'in_progress', 'scheduled' => 'info', default => 'neutral' })
<x-account-layout>
    <x-slot:title>Changes</x-slot:title>
    <x-slot:heading>Changes</x-slot:heading>
    <x-slot:lead>Every change to the service is asked for, assessed, decided, scheduled, carried out and reviewed here.</x-slot:lead>
    <x-slot:actions>
        @if ($canRequest)<x-ds.button icon="plus" :href="route('changes.create')">Ask for a change</x-ds.button>@endif
        @can('viewAny', \App\Models\Release::class)<x-ds.button variant="quiet" icon="calendar" :href="route('releases.calendar')">Calendar</x-ds.button>@endcan
        @can('configure', \App\Models\ChangeRequest::class)<x-ds.button variant="quiet" icon="sliders" :href="route('changes.policies')">Who approves</x-ds.button>@endcan
    </x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        <nav class="rg-tabs" aria-label="Which changes">
            @foreach (['open' => 'Open', 'waiting' => 'Waiting for a decision', 'scheduled' => 'Approved and scheduled', 'finished' => 'Carried out', 'mine' => 'Mine', 'all' => 'All'] as $key => $label)<a href="{{ route('changes.index', ['show' => $key, 'type' => $type?->value]) }}" @if ($show === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>
        <nav class="rg-tabs" aria-label="Which type">
            <a href="{{ route('changes.index', ['show' => $show]) }}" @if ($type === null) aria-current="page" @endif>Every type</a>
            @foreach ($types as $t)<a href="{{ route('changes.index', ['show' => $show, 'type' => $t->value]) }}" @if ($type === $t) aria-current="page" @endif>{{ $t->label() }}</a>@endforeach
        </nav>

        @if ($changes->isEmpty())
            <x-ds.empty-state title="No change here" icon="edit">When something in the service is going to change, ask for it here so it can be decided before it is done.</x-ds.empty-state>
        @else
            <x-ds.table caption="Changes">
                <x-slot:head><tr><th scope="col">Change</th><th scope="col">Type</th><th scope="col">State</th><th scope="col">Window</th><th scope="col">Asked by</th></tr></x-slot:head>
                @foreach ($changes as $c)
                    <tr>
                        <td data-label="Change"><a href="{{ route('changes.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                        <td data-label="Type">{{ $c->type->label() }}</td>
                        <td data-label="State"><x-ds.badge :tone="$tone($c->status)">{{ $c->status->label() }}</x-ds.badge></td>
                        <td data-label="Window" class="rg-code">@if ($c->window_start){{ $c->window_start->setTimezone($tz)->format('j M Y, H:i') }}@else Not set @endif</td>
                        <td data-label="Asked by">{{ $c->requester?->name }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$changes" />
        @endif
    </div>
</x-account-layout>
