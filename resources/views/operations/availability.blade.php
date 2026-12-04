@php($pct = fn (?float $p) => $p === null ? 'No record' : rtrim(rtrim(number_format($p, 3), '0'), '.').'%')
<x-account-layout>
    <x-slot:title>Availability</x-slot:title>
    <x-slot:heading>Availability</x-slot:heading>
    <x-slot:lead>Counted from heartbeats the service wrote while it was running, and from the outages on record. A gap in the heartbeats is recorded as an unplanned outage when the service comes back. Planned outages are taken out of both sides of the sum.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('operations')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $current['alive'] ? 'clear' : 'attention' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $current['last_seen'] === null ? 'No heartbeat has been recorded yet, so there is no figure to show.' : ($current['alive'] ? 'Alive: the last heartbeat was '.$current['minutes_ago'].' minutes ago.' : 'No heartbeat for '.$current['minutes_ago'].' minutes.') }}</span>
        </div>

        <dl class="sp-readouts">
            <div><dt>Last 90 days</dt><dd>{{ $pct($quarter['percent']) }}</dd></div>
            <div><dt>Downtime, 90 days</dt><dd>{{ $quarter['downtime_minutes'] }} min</dd></div>
            <div><dt>Planned, 90 days</dt><dd>{{ $quarter['planned_minutes'] }} min</dd></div>
            <div><dt>Measured since</dt><dd>{{ $quarter['since']?->format('j M Y') ?? 'Not yet' }}</dd></div>
        </dl>

        <section class="rg-section" aria-labelledby="months">
            <h2 id="months">By month</h2>
            <x-chart.bars title="Availability by month" :rows="collect($months)->filter(fn ($m) => $m['percent'] !== null)->map(fn ($m) => ['label' => $m['month'], 'value' => max(0, $m['percent'] - 90), 'shown' => $pct($m['percent'])])->values()->all()" unit="Available" group="Month" :table="false" />
            <x-ds.table caption="Availability by month, newest first">
                <x-slot:head><tr><th scope="col">Month</th><th scope="col" class="is-num">Available</th><th scope="col" class="is-num">Downtime</th></tr></x-slot:head>
                @foreach ($months as $m)<tr><td data-label="Month" class="rg-code">{{ $m['month'] }}</td><td data-label="Available" class="is-num rg-code">{{ $pct($m['percent']) }}</td><td data-label="Downtime" class="is-num rg-code">{{ $m['downtime_minutes'] }} min</td></tr>@endforeach
            </x-ds.table>
            <p class="rg-summary">The bars start at 90% so that small differences can be seen; the table has the figures.</p>
        </section>

        <section class="rg-section" aria-labelledby="outages">
            <h2 id="outages">Outages on record</h2>
            @if ($outages->isEmpty())
                <x-ds.empty-state title="No outage recorded" icon="check-circle">None, planned or unplanned.</x-ds.empty-state>
            @else
                <x-ds.table caption="Outages, newest first">
                    <x-slot:head><tr><th scope="col">Kind</th><th scope="col">From</th><th scope="col">To</th><th scope="col">What happened</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($outages as $o)
                        <tr>
                            <td data-label="Kind"><x-ds.badge :tone="$o->kind === 'planned' ? 'neutral' : 'crit'">{{ ucfirst($o->kind) }}{{ $o->source === 'gap' ? ', found afterwards' : '' }}</x-ds.badge></td>
                            <td data-label="From" class="rg-code">{{ $o->started_at->format('j M Y H:i') }}</td>
                            <td data-label="To" class="rg-code">{{ $o->ended_at?->format('j M Y H:i') ?? 'Still going' }}</td>
                            <td data-label="What happened">{{ $o->summary }}</td>
                            @if ($manage)<td data-label="Actions">@if ($o->ended_at === null)<form method="POST" action="{{ route('operations.outages.close', $o) }}" class="sp-inline">@csrf<x-ds.input label="Ended" name="ended_at" type="datetime-local" required /><x-ds.button type="submit" variant="quiet" icon="check">Close it</x-ds.button></form>@endif</td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>

        @if ($manage)
            <x-ds.panel title="Record an outage">
                <form method="POST" action="{{ route('operations.outages.store') }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.select label="Kind" name="kind" :options="['unplanned' => 'Unplanned', 'planned' => 'Planned (maintenance window)']" :selected="old('kind', 'unplanned')" />
                        <x-ds.input label="From" name="started_at" type="datetime-local" required />
                        <x-ds.input label="To" name="ended_at" type="datetime-local" hint="Leave empty if it is still going." />
                    </div>
                    <x-ds.input label="What happened" name="summary" required maxlength="300" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Record it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
