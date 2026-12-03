@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Movements</x-slot:title>
    <x-slot:heading>Movements</x-slot:heading>
    <x-slot:lead>Moving an asset to another place, department, cost centre or person is requested, approved by someone else, sent off, and confirmed by scanning it at the other end. The register changes only then.</x-slot:lead>
    <x-slot:actions>
        @if ($canExport)<x-ds.button variant="quiet" icon="download" :href="route('movements.export', array_filter($filters))">Export CSV</x-ds.button>@endif
        @if ($canRequest)<x-ds.button icon="plus" :href="route('movements.create')">Move assets</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        @if ($overdue > 0)
            <x-ds.alert tone="cau" title="{{ $overdue }} on the way and past the day they were expected"><a href="{{ route('movements.index', ['overdue' => 1]) }}">Show them</a></x-ds.alert>
        @endif

        <form method="GET" action="{{ route('movements.index') }}" class="rg-filters" role="search" aria-label="Filter the movements">
            <div class="rg-filters__grid">
                <x-ds.input label="Search" name="q" type="search" :value="$filters['q'] ?? ''" hint="A reference or an asset number." />
                <x-ds.select label="State" name="status" :options="['' => 'Any'] + collect($statuses)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :selected="$filters['status'] ?? ''" />
            </div>
            <div class="rg-filters__row">
                <x-ds.checkbox name="overdue" value="1" label="Only those past their expected arrival" :checked="$filters['overdue']" />
                <div class="rg-filters__buttons">
                    <x-ds.button type="submit" icon="filter">Apply filters</x-ds.button>
                    @if (array_filter($filters))<x-ds.button variant="quiet" :href="route('movements.index')">Clear</x-ds.button>@endif
                </div>
            </div>
        </form>

        @if ($movements->isEmpty())
            @if (array_filter($filters))
                <x-ds.empty-state title="No movement matches" icon="search">Change or clear the filters to see more.</x-ds.empty-state>
            @else
                <x-ds.empty-state title="No movements yet" icon="truck">When assets are moved, each request is listed here with who asked, who approved and whether it arrived.</x-ds.empty-state>
            @endif
        @else
            <x-ds.table caption="Movements, newest first">
                <x-slot:head><tr><th scope="col">Movement</th><th scope="col">State</th><th scope="col" class="is-num">Assets</th><th scope="col">Going to</th><th scope="col">Planned</th><th scope="col">Expected</th><th scope="col">Requested by</th></tr></x-slot:head>
                @foreach ($movements as $m)
                    <tr>
                        <td data-label="Movement"><a href="{{ route('movements.show', $m) }}">{{ $m->reference }}</a></td>
                        <td data-label="State">
                            <x-ds.badge :tone="['requested' => 'info', 'approved' => 'info', 'in_transit' => $m->isOverdue() ? 'cau' : 'info', 'completed' => 'pos', 'rejected' => 'crit', 'cancelled' => 'neutral'][$m->status->value]">{{ $m->status->label() }}</x-ds.badge>
                            @if ($m->isOverdue())<span class="rg-sub">Past its expected day</span>@endif
                        </td>
                        <td data-label="Assets" class="is-num rg-code">{{ $m->items_count }}</td>
                        <td data-label="Going to">{{ collect([$m->toLocation?->name, $m->toDepartment?->name])->filter()->implode(', ') ?: 'See the movement' }}</td>
                        <td data-label="Planned" class="rg-code">{{ $m->planned_on->format('j M Y') }}</td>
                        <td data-label="Expected" class="rg-code">{{ $m->expected_arrival_on?->format('j M Y') ?? 'Not set' }}</td>
                        <td data-label="Requested by">{{ $m->requester?->name }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$movements" />
        @endif
    </div>
</x-account-layout>
