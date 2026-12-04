<x-account-layout>
    <x-slot:title>Release calendar</x-slot:title>
    <x-slot:heading>Release calendar</x-slot:heading>
    <x-slot:lead>What is planned to go live and the windows of the changes that touch the service, so two things on the same day are seen together.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('releases.index')">Back to the releases</x-ds.button></x-slot:actions>

    <div class="rg-page">
        <nav class="gv-month" aria-label="Month">
            <a href="{{ route('releases.calendar', ['month' => $previous]) }}">Earlier</a>
            <strong>{{ $first->format('F Y') }}</strong>
            <a href="{{ route('releases.calendar', ['month' => $next]) }}">Later</a>
        </nav>

        @if ($days === [])
            <x-ds.empty-state title="Nothing planned this month" icon="calendar">No release is planned and no change has a window in {{ $first->format('F Y') }}.</x-ds.empty-state>
        @else
            <ol class="gv-days">
                @foreach ($days as $date => $items)
                    <li>
                        <h2 class="gv-day">{{ \Illuminate\Support\Carbon::parse($date)->format('l j F') }}</h2>
                        <ul class="gv-items">
                            @foreach ($items['releases'] ?? [] as $r)<li><x-ds.badge tone="info">Release</x-ds.badge> <a href="{{ route('releases.show', $r) }}">{{ $r->reference }}</a> {{ $r->name }}</li>@endforeach
                            @foreach ($items['changes'] ?? [] as $c)<li><x-ds.badge>{{ $c->type->label() }}</x-ds.badge> <a href="{{ route('changes.show', $c) }}">{{ $c->reference }}</a> {{ $c->title }} <span class="rg-sub">{{ $c->window_start->setTimezone($tz)->format('H:i') }} to {{ $c->window_end->setTimezone($tz)->format('H:i') }}, {{ $c->status->label() }}</span></li>@endforeach
                        </ul>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</x-account-layout>
