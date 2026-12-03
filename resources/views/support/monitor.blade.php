@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Service levels</x-slot:title>
    <x-slot:heading>Service levels</x-slot:heading>
    <x-slot:lead>Where the response and fix targets stand right now, and how often they were met. Every figure counts real calls; time is counted in support hours.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('support.index')">Back to the calls</x-ds.button>
        @can('configure', \App\Models\SupportCall::class)<x-ds.button variant="quiet" icon="sliders" :href="route('support.settings')">Hours and targets</x-ds.button>@endcan
    </x-slot:actions>

    <div class="rg-page">
        @php($breached = $s['response']['breached'] + $s['resolution']['breached'])
        <div class="cr-state" data-state="{{ $breached > 0 ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $s['open'] === 0 ? 'No call is open.' : ($breached > 0 ? $breached.' target'.($breached === 1 ? ' is' : 's are').' missed right now.' : 'Every open call is inside its targets.') }}</span>
        </div>

        <section class="rg-section" aria-labelledby="open">
            <h2 id="open">Open now</h2>
            <dl class="sp-readouts">
                <div><dt>Open calls</dt><dd>{{ $s['open'] }}</dd></div>
                <div><dt>Not given to anyone</dt><dd>{{ $s['unassigned'] }}</dd></div>
                <div><dt>Escalated</dt><dd>{{ $s['escalated'] }}</dd></div>
                <div><dt>Waiting (clock stopped)</dt><dd>{{ $s['waiting'] }}</dd></div>
                @foreach ([1, 2, 3] as $line)<div><dt>{{ \App\Services\Support\SupportLines::label($line) }}</dt><dd>{{ $s['by_line'][$line] ?? 0 }}</dd></div>@endforeach
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="targets">
            <h2 id="targets">Against their targets</h2>
            <x-ds.table caption="Open calls by how they stand against each target">
                <x-slot:head><tr><th scope="col">Target</th><th scope="col" class="is-num">Within</th><th scope="col" class="is-num">Close to it</th><th scope="col" class="is-num">Missed</th></tr></x-slot:head>
                <tr><td data-label="Target">Respond (not yet answered)</td><td data-label="Within" class="is-num rg-code">{{ $s['response']['ok'] }}</td><td data-label="Close to it" class="is-num rg-code">{{ $s['response']['warning'] }}</td><td data-label="Missed" class="is-num rg-code">{{ $s['response']['breached'] }}</td></tr>
                <tr><td data-label="Target">Fix (clock running)</td><td data-label="Within" class="is-num rg-code">{{ $s['resolution']['ok'] }}</td><td data-label="Close to it" class="is-num rg-code">{{ $s['resolution']['warning'] }}</td><td data-label="Missed" class="is-num rg-code">{{ $s['resolution']['breached'] }}</td></tr>
            </x-ds.table>
        </section>

        @if ($s['worst']->isNotEmpty())
            <section class="rg-section" aria-labelledby="worst">
                <h2 id="worst">Past their fix target, longest first</h2>
                <x-ds.table caption="Calls past their fix target">
                    <x-slot:head><tr><th scope="col">Call</th><th scope="col">Priority</th><th scope="col">With</th><th scope="col">Was due</th></tr></x-slot:head>
                    @foreach ($s['worst'] as $c)
                        <tr>
                            <td data-label="Call"><a href="{{ route('support.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                            <td data-label="Priority">{{ $c->priority->label() }}</td>
                            <td data-label="With">{{ $c->assignee?->name ?? 'Nobody yet' }}</td>
                            <td data-label="Was due" class="rg-code">{{ $c->resolution_due_at->setTimezone($tz)->format('j M, H:i') }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
            </section>
        @endif

        <section class="rg-section" aria-labelledby="met">
            <div class="rg-section__head">
                <h2 id="met">How often the targets were met</h2>
                <form method="GET" action="{{ route('support.monitor') }}" class="sp-inline">
                    <x-ds.select label="Over the last" name="days" :options="['7' => '7 days', '30' => '30 days', '90' => '90 days']" :selected="(string) $s['days']" />
                    <x-ds.button type="submit" variant="quiet" icon="filter">Show</x-ds.button>
                </form>
            </div>
            @php($c = $s['compliance'])
            @if ($c['total'] === 0)
                <x-ds.empty-state title="Nothing was resolved in this period" icon="clock">The share of calls that met their targets is worked out from calls resolved in the period, so there is nothing to show yet.</x-ds.empty-state>
            @else
                <dl class="sp-readouts">
                    <div><dt>Calls resolved</dt><dd>{{ $c['total'] }}</dd></div>
                    <div><dt>Answered in time</dt><dd>{{ $c['response_percent'] }}%</dd></div>
                    <div><dt>Fixed in time</dt><dd>{{ $c['resolution_percent'] }}%</dd></div>
                    @foreach ($c['policies'] as $p)<div><dt>{{ $p['name'] }} promises</dt><dd>{{ $p['target'] }}%</dd></div>@endforeach
                </dl>
                <p class="rg-summary">{{ $c['resolution_percent'] >= ($c['target'] ?? 0) ? 'The fix target is being met overall.' : 'The fix target is not being met overall: '.$c['resolution_percent'].'% against the '.$c['target'].'% promised by the standard service.' }}</p>
                <x-ds.table caption="Calls resolved in the period, by priority">
                    <x-slot:head><tr><th scope="col">Priority</th><th scope="col" class="is-num">Resolved</th><th scope="col" class="is-num">Fixed in time</th></tr></x-slot:head>
                    @foreach ($c['by_priority'] as $priority => $row)
                        <tr><td data-label="Priority">{{ ucfirst($priority) }}</td><td data-label="Resolved" class="is-num rg-code">{{ $row['total'] }}</td><td data-label="Fixed in time" class="is-num rg-code">{{ $row['total'] === 0 ? 'None resolved' : $row['resolution_met'].' ('.round(100 * $row['resolution_met'] / $row['total']).'%)' }}</td></tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>
    </div>
</x-account-layout>
