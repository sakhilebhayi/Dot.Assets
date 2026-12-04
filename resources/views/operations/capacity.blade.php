@php($fmt = fn (int $b) => $b >= 1073741824 ? number_format($b / 1073741824, 2).' GB' : ($b >= 1048576 ? number_format($b / 1048576, 1).' MB' : number_format($b / 1024, 0).' KB'))
<x-account-layout>
    <x-slot:title>Capacity</x-slot:title>
    <x-slot:heading>Capacity</x-slot:heading>
    <x-slot:lead>How big the database and the private files are, how fast they are growing, and the health of the SQLite write-ahead log. A snapshot is taken once a day when the host runs it.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        <div class="cr-state" data-state="{{ $wal['wal_ok'] ? 'clear' : 'attention' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $wal['note'] }}</span>
        </div>

        <dl class="sp-readouts">
            <div><dt>Database now</dt><dd>{{ $fmt($live[0]) }}</dd></div>
            <div><dt>Write-ahead log</dt><dd>{{ $wal['journal_mode'] === null ? 'Not SQLite' : $fmt($wal['wal_bytes']) }}</dd></div>
            <div><dt>Journal mode</dt><dd>{{ $wal['journal_mode'] ?? 'Not applicable' }}</dd></div>
            @if ($latest)<div><dt>Private files (snapshot)</dt><dd>{{ $fmt($latest->storage_bytes) }}</dd></div>@endif
        </dl>

        <section class="rg-section" aria-labelledby="growth">
            <h2 id="growth">Growth</h2>
            @if ($snapshots->isEmpty())
                <x-ds.empty-state title="No snapshot yet" icon="chart">The first snapshot is taken by <code>assets:capacity-snapshot</code>, which the host runs once a day when it runs everything. Until then there is no history to show and no projection is made.</x-ds.empty-state>
            @else
                <p class="rg-summary">@if ($projection)In the last {{ \Carbon\CarbonImmutable::parse($projection['from'])->diffInDays(\Carbon\CarbonImmutable::parse($projection['to'])) }} days the database and files grew by about {{ $fmt((int) max(0, $projection['per_day_bytes'])) }} a day. At that rate they will hold about {{ $fmt($projection['in_90_days_bytes']) }} in 90 days. A straight line through the oldest and newest snapshot; it is not a forecast.@else Not enough history to project: it needs two snapshots at least a week apart.@endif</p>
                <x-ds.table caption="Snapshots, newest first">
                    <x-slot:head><tr><th scope="col">Day</th><th scope="col" class="is-num">Database</th><th scope="col" class="is-num">Log</th><th scope="col" class="is-num">Files</th></tr></x-slot:head>
                    @foreach ($snapshots as $s)<tr><td data-label="Day" class="rg-code">{{ $s->taken_on->format('j M Y') }}</td><td data-label="Database" class="is-num rg-code">{{ $fmt($s->db_bytes) }}</td><td data-label="Log" class="is-num rg-code">{{ $fmt($s->wal_bytes) }}</td><td data-label="Files" class="is-num rg-code">{{ $fmt($s->storage_bytes) }}</td></tr>@endforeach
                </x-ds.table>
                <x-chart.bars title="The largest tables by rows, latest snapshot" :rows="collect($tables)->map(fn ($n, $t) => ['label' => $t, 'value' => $n, 'shown' => number_format($n)])->values()->all()" unit="Rows" group="Table" />
            @endif
        </section>
    </div>
</x-account-layout>
