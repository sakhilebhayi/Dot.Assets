@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Support</x-slot:title>
    <x-slot:heading>Support</x-slot:heading>
    <x-slot:lead>{{ $staff ? 'Every call in the queue, in the order they are due. Open one to work it, hand it up a line, or resolve it.' : 'The calls you have logged and where each one stands.' }}</x-slot:lead>
    <x-slot:actions>
        @can('viewAny', \App\Models\Incident::class)<x-ds.button variant="quiet" icon="clock" :href="route('support.monitor')">Service levels</x-ds.button>@endcan
        @if ($canExport)<x-ds.button variant="quiet" icon="download" :href="route('support.export', array_filter($filters))">Export CSV</x-ds.button>@endif
        @if ($canCreate)<x-ds.button icon="plus" :href="route('support.create')">Log a call</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif

        <form method="GET" action="{{ route('support.index') }}" class="rg-filters" role="search" aria-label="Filter the calls">
            <div class="rg-filters__grid">
                <x-ds.input label="Search" name="q" type="search" :value="$filters['q']" hint="A reference or part of the title." />
                <x-ds.select label="Show" name="scope" :options="['open' => 'Open calls', 'resolved' => 'Waiting for confirmation', 'closed' => 'Closed or cancelled', 'all' => 'All']" :selected="$filters['scope']" />
                <x-ds.select label="Kind" name="kind" :options="['' => 'Any'] + collect($kinds)->mapWithKeys(fn ($k) => [$k->value => $k->label()])->all()" :selected="$filters['kind']" />
                <x-ds.select label="Priority" name="priority" :options="['' => 'Any'] + collect($priorities)->mapWithKeys(fn ($p) => [$p->value => $p->label()])->all()" :selected="$filters['priority']" />
                @if ($staff)
                    <x-ds.select label="Line" name="line" :options="['' => 'Any', '1' => 'Line 1', '2' => 'Line 2', '3' => 'Line 3']" :selected="$filters['line']" />
                    <x-ds.select label="Service level" name="sla" :options="['' => 'Any', 'breached' => 'Target missed', 'warning' => 'Close to target']" :selected="$filters['sla']" />
                @endif
            </div>
            <div class="rg-filters__row">
                @if ($staff)
                    <x-ds.checkbox name="mine" value="1" label="Given to me" :checked="$filters['mine']" />
                    <x-ds.checkbox name="unassigned" value="1" label="Not yet given to anyone" :checked="$filters['unassigned']" />
                @endif
                <div class="rg-filters__buttons">
                    <x-ds.button type="submit" icon="filter">Apply filters</x-ds.button>
                    @if (array_filter($filters, fn ($v, $k) => $k === 'scope' ? $v !== 'open' : $v, ARRAY_FILTER_USE_BOTH))<x-ds.button variant="quiet" :href="route('support.index')">Clear</x-ds.button>@endif
                </div>
            </div>
        </form>

        @if ($calls->isEmpty())
            @if (array_filter($filters, fn ($v, $k) => $k === 'scope' ? $v !== 'open' : $v, ARRAY_FILTER_USE_BOTH))
                <x-ds.empty-state title="No call matches" icon="search">Change or clear the filters to see more.</x-ds.empty-state>
            @else
                <x-ds.empty-state title="{{ $staff ? 'The queue is empty' : 'You have not logged a call' }}" icon="help">
                    {{ $staff ? 'When someone logs a call it appears here with its priority and the time left to respond and to fix it.' : 'If something is wrong with an asset or with the register, log a call and follow it here.' }}
                    @if ($canCreate)<div class="rg-empty-action"><x-ds.button icon="plus" :href="route('support.create')">Log a call</x-ds.button></div>@endif
                </x-ds.empty-state>
            @endif
        @else
            <x-ds.table caption="Support calls">
                <x-slot:head><tr><th scope="col">Call</th><th scope="col">Priority</th><th scope="col">State</th>@if ($staff)<th scope="col">Response</th><th scope="col">Fix</th><th scope="col">Line</th><th scope="col">With</th>@endif<th scope="col">Logged</th></tr></x-slot:head>
                @foreach ($calls as $c)
                    @php($state = $sla[$c->getKey()])
                    <tr>
                        <td data-label="Call"><a href="{{ route('support.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                        <td data-label="Priority"><x-ds.badge :tone="['critical' => 'crit', 'high' => 'cau', 'medium' => 'info', 'low' => 'neutral'][$c->priority->value]">{{ $c->priority->label() }}</x-ds.badge></td>
                        <td data-label="State">{{ $c->status->label() }}@if ($c->escalation_count > 0)<span class="rg-sub">Escalated {{ $c->escalation_count }} {{ \Illuminate\Support\Str::plural('time', $c->escalation_count) }}</span>@endif</td>
                        @if ($staff)
                            <td data-label="Response"><x-ds.badge :tone="\App\Support\SupportView::tone($state['response'])">{{ \App\Support\SupportView::word($state['response']) }}</x-ds.badge></td>
                            <td data-label="Fix"><x-ds.badge :tone="\App\Support\SupportView::tone($state['resolution'])">{{ \App\Support\SupportView::word($state['resolution']) }}</x-ds.badge>@if ($c->resolution_due_at && $c->status->isOpen())<span class="rg-sub rg-code">Due {{ $c->resolution_due_at->setTimezone($tz)->format('j M, H:i') }}</span>@endif</td>
                            <td data-label="Line" class="rg-code">{{ $c->line }}</td>
                            <td data-label="With">{{ $c->assignee?->name ?? 'Nobody yet' }}</td>
                        @endif
                        <td data-label="Logged" class="rg-code">{{ $c->created_at->setTimezone($tz)->format('j M Y') }}@if ($staff)<span class="rg-sub">{{ $c->requester?->name }}</span>@endif</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$calls" />
        @endif
    </div>
</x-account-layout>
