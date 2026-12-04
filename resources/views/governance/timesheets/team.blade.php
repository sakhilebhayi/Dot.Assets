@php($dur = fn (int $m) => \App\Support\SupportView::duration($m))
@php($tone = fn ($s) => match ($s->value) { 'approved' => 'pos', 'rejected' => 'crit', 'submitted' => 'info', default => 'neutral' })
<x-account-layout>
    <x-slot:title>Everyone's time</x-slot:title>
    <x-slot:heading>Everyone's time</x-slot:heading>
    <x-slot:lead>Utilisation is approved time against the capacity of the weeks chosen. Time still waiting for approval is shown beside it and never counted.</x-slot:lead>
    <x-slot:actions>
        @can('create', \App\Models\Timesheet::class)<x-ds.button variant="quiet" icon="clock" :href="route('timesheets.index')">My timesheet</x-ds.button>@endcan
        @can('approve', \App\Models\Timesheet::class)<x-ds.button variant="quiet" icon="check-circle" :href="route('timesheets.approvals')">For approval</x-ds.button>@endcan
        @if ($canExport)<x-ds.button variant="quiet" icon="download" :href="route('timesheets.export', ['from' => $from->toDateString(), 'to' => $to->toDateString()])">Export CSV</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        <form method="GET" action="{{ route('timesheets.team') }}" class="rg-filters" aria-label="Choose the period">
            <div class="rg-filters__grid">
                <x-ds.input label="From" name="from" type="date" :value="$from->toDateString()" id="from" />
                <x-ds.input label="To" name="to" type="date" :value="$to->toDateString()" id="to" />
            </div>
            <div class="rg-filters__buttons"><x-ds.button type="submit" variant="quiet" icon="filter">Show</x-ds.button></div>
        </form>

        <dl class="sp-readouts">
            <div><dt>Weeks in the period</dt><dd>{{ $utilisation['weeks'] }}</dd></div>
            <div><dt>Approved time</dt><dd>{{ $dur($utilisation['approved']) }}</dd></div>
            <div><dt>Waiting for approval</dt><dd>{{ $dur($utilisation['pending']) }}</dd></div>
            <div><dt>Capacity of one person</dt><dd>{{ $dur($utilisation['capacity'] * $utilisation['weeks']) }}</dd></div>
        </dl>

        <section class="rg-section" aria-labelledby="people">
            <h2 id="people">Utilisation by person</h2>
            @if (count($utilisation['people']) === 0)
                <x-ds.empty-state title="No time in this period" icon="clock">Submitted and approved timesheets appear here.</x-ds.empty-state>
            @else
                <x-ds.table caption="Utilisation by person">
                    <x-slot:head><tr><th scope="col">Person</th><th scope="col" class="is-num">Approved</th><th scope="col" class="is-num">Waiting</th><th scope="col" class="is-num">Capacity</th><th scope="col" class="is-num">Utilisation</th></tr></x-slot:head>
                    @foreach ($utilisation['people'] as $p)
                        <tr>
                            <th scope="row" data-label="Person">{{ $p['name'] }}</th>
                            <td data-label="Approved" class="is-num rg-code">{{ $dur($p['approved']) }}</td>
                            <td data-label="Waiting" class="is-num rg-code">{{ $dur($p['pending']) }}</td>
                            <td data-label="Capacity" class="is-num rg-code">{{ $dur($p['capacity']) }}</td>
                            <td data-label="Utilisation" class="is-num rg-code">{{ $p['percent'] === null ? 'No data' : $p['percent'].'%' }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>

        @if (count($utilisation['by_activity']) > 0)
            <section class="rg-section" aria-labelledby="activity">
                <h2 id="activity">Approved time by activity</h2>
                <dl class="sp-readouts">
                    @foreach ($activities as $a)@if (isset($utilisation['by_activity'][$a->value]))<div><dt>{{ $a->label() }}</dt><dd>{{ $dur($utilisation['by_activity'][$a->value]) }}</dd></div>@endif @endforeach
                </dl>
                @if (count($utilisation['by_contract']) > 0)
                    <h3>By contract</h3>
                    <dl class="sp-readouts">@foreach ($utilisation['by_contract'] as $id => $minutes)<div><dt>{{ $contracts[$id] ?? 'A removed contract' }}</dt><dd>{{ $dur($minutes) }}</dd></div>@endforeach</dl>
                @endif
            </section>
        @endif

        <section class="rg-section" aria-labelledby="sheets">
            <h2 id="sheets">Weekly sheets</h2>
            @if ($sheets->isEmpty())
                <p class="ds-muted">No sheet falls in this period.</p>
            @else
                <x-ds.table caption="Weekly sheets">
                    <x-slot:head><tr><th scope="col">Week of</th><th scope="col">Person</th><th scope="col">State</th><th scope="col" class="is-num">Time</th></tr></x-slot:head>
                    @foreach ($sheets as $s)
                        <tr>
                            <td data-label="Week of" class="rg-code"><a href="{{ route('timesheets.show', $s) }}">{{ $s->week_start->format('j M Y') }}</a></td>
                            <td data-label="Person">{{ $s->owner?->name }}</td>
                            <td data-label="State"><x-ds.badge :tone="$tone($s->status)">{{ $s->status->label() }}</x-ds.badge></td>
                            <td data-label="Time" class="is-num rg-code">{{ $dur($s->total_minutes) }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
                <x-ds.pagination :paginator="$sheets" />
            @endif
        </section>
    </div>
</x-account-layout>
