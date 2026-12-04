<x-account-layout>
    <x-slot:title>Timesheets for approval</x-slot:title>
    <x-slot:heading>Timesheets for approval</x-slot:heading>
    <x-slot:lead>Weeks waiting for a decision. You cannot decide your own.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="users" :href="route('timesheets.team')">Everyone's time</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @if ($sheets->isEmpty())
            <x-ds.empty-state title="Nothing is waiting" icon="check-circle">When someone submits a week it appears here.</x-ds.empty-state>
        @else
            <x-ds.table caption="Timesheets waiting for approval">
                <x-slot:head><tr><th scope="col">Person</th><th scope="col">Week of</th><th scope="col" class="is-num">Time</th><th scope="col">Submitted</th><th scope="col"><span class="ds-visually-hidden">Open</span></th></tr></x-slot:head>
                @foreach ($sheets as $s)
                    <tr>
                        <th scope="row" data-label="Person">{{ $s->owner?->name }}</th>
                        <td data-label="Week of" class="rg-code">{{ $s->week_start->format('j M Y') }}</td>
                        <td data-label="Time" class="is-num rg-code">{{ \App\Support\SupportView::duration($s->total_minutes) }}</td>
                        <td data-label="Submitted" class="rg-code">{{ $s->submitted_at?->format('j M Y, H:i') }}</td>
                        <td data-label="Open">@if ($s->user_id === $me)<span class="ds-muted">Yours, someone else decides</span>@else<a href="{{ route('timesheets.show', $s) }}">Review it</a>@endif</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$sheets" />
        @endif
    </div>
</x-account-layout>
