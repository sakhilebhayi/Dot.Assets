@php
    $money = fn ($c) => \App\Support\Cents::format((int) $c);
    $signed = fn ($c) => ($c < 0 ? '-' : '').\App\Support\Cents::format((int) abs($c));
@endphp
<x-account-layout>
    <x-slot:title>Disposals</x-slot:title>
    <x-slot:heading>Disposals</x-slot:heading>
    <x-slot:lead>Selling, scrapping, donating or writing off an asset is requested, approved for the asset side and for finance by two other people, and then carried out. The asset becomes disposed of only then.</x-slot:lead>
    <x-slot:actions>
        @if ($canExport)<x-ds.button variant="quiet" icon="download" :href="route('disposals.export', array_filter($filters))">Export CSV</x-ds.button>@endif
        @if ($canRequest)<x-ds.button icon="plus" :href="route('disposals.create')">Dispose of an asset</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        <form method="GET" action="{{ route('disposals.index') }}" class="rg-filters" role="search" aria-label="Filter the disposals">
            <div class="rg-filters__grid">
                <x-ds.input label="Search" name="q" type="search" :value="$filters['q'] ?? ''" hint="A reference or an asset number." />
                <x-ds.select label="State" name="status" :options="['' => 'Any'] + collect($statuses)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :selected="$filters['status'] ?? ''" />
                <x-ds.select label="Method" name="method" :options="['' => 'Any'] + collect($methods)->mapWithKeys(fn ($m) => [$m->value => $m->label()])->all()" :selected="$filters['method'] ?? ''" />
            </div>
            <div class="rg-filters__row"><div class="rg-filters__buttons">
                <x-ds.button type="submit" icon="filter">Apply filters</x-ds.button>
                @if (array_filter($filters))<x-ds.button variant="quiet" :href="route('disposals.index')">Clear</x-ds.button>@endif
            </div></div>
        </form>

        @if ((int) $totals->n > 0)
            <dl class="rg-facts" aria-label="Carried out, for this list">
                <div><dt>Carried out</dt><dd class="is-num">{{ number_format((int) $totals->n) }}</dd></div>
                <div><dt>Proceeds</dt><dd class="is-num">{{ $money($totals->proceeds) }}</dd></div>
                <div><dt>Carrying value</dt><dd class="is-num">{{ $money($totals->carrying) }}</dd></div>
                <div><dt>Gain or loss</dt><dd class="is-num">{{ $signed($totals->gain) }}</dd></div>
            </dl>
        @endif

        @if ($rows->isEmpty())
            @if (array_filter($filters))
                <x-ds.empty-state title="No disposal matches" icon="search">Change or clear the filters to see more.</x-ds.empty-state>
            @else
                <x-ds.empty-state title="No disposals yet" icon="return">Each disposal, and each write-off made from a reconciliation case, is listed here with its proceeds and its gain or loss.</x-ds.empty-state>
            @endif
        @else
            <x-ds.table caption="Disposals, newest first">
                <x-slot:head><tr><th scope="col">Disposal</th><th scope="col">Asset</th><th scope="col">Method</th><th scope="col">State</th><th scope="col">Date</th><th scope="col" class="is-num">Proceeds</th><th scope="col">Requested by</th></tr></x-slot:head>
                @foreach ($rows as $d)
                    <tr>
                        <td data-label="Disposal"><a href="{{ route('disposals.show', $d) }}">{{ $d->reference }}</a></td>
                        <td data-label="Asset">{{ $d->asset?->asset_number }}<span class="rg-sub">{{ $d->asset?->description }}</span></td>
                        <td data-label="Method">{{ $d->method->label() }}</td>
                        <td data-label="State"><x-ds.badge :tone="['requested' => 'info', 'asset_approved' => 'info', 'approved' => 'info', 'completed' => 'pos', 'rejected' => 'crit', 'cancelled' => 'neutral'][$d->status->value]">{{ $d->status->label() }}</x-ds.badge></td>
                        <td data-label="Date" class="rg-code">{{ $d->disposal_on->format('j M Y') }}</td>
                        <td data-label="Proceeds" class="is-num rg-code">{{ $money($d->proceeds_cents) }}</td>
                        <td data-label="Requested by">{{ $d->requester?->name }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$rows" />
        @endif
    </div>
</x-account-layout>
