<x-account-layout>
    <x-slot:title>{{ $d['label'] }} dashboard</x-slot:title>
    <x-slot:heading>{{ $d['label'] }} dashboard</x-slot:heading>
    <x-slot:lead>{{ $d['lead'] }} Every figure is counted from the records and opens as a report.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="chart" :href="route('dashboards.index')">All dashboards</x-ds.button>
        @if ($canGovernance)<x-ds.button variant="quiet" icon="star" :href="route('governance.index')">Governance</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        <div class="rp-widgets">
            @foreach ($d['widgets'] as $w)
                <section class="rp-widget" aria-label="{{ $w['title'] }}">
                    <x-chart.bars :title="$w['title']" :rows="$w['rows']" :unit="$w['unit']" :group="$w['group']" />
                    <p class="rp-widget__link"><a href="{{ route('reports.show', ['report' => $w['report']] + $w['query']) }}">Open as a report: {{ $w['reportLabel'] }}</a></p>
                    @if ($w['truncated'])<p class="rg-summary">Only the largest groups are shown.</p>@endif
                </section>
            @endforeach
        </div>
    </div>
</x-account-layout>
