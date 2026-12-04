<x-account-layout>
    <x-slot:title>Dashboards</x-slot:title>
    <x-slot:heading>Dashboards</x-slot:heading>
    <x-slot:lead>Each dashboard is built from the same reports you can open yourself, so it shows only what your role may see.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="list" :href="route('reports.index')">Reports</x-ds.button>
    </x-slot:actions>

    <div class="rg-page">
        @if ($dashboards === [])
            <x-ds.empty-state title="No dashboard for your role yet" icon="chart">A dashboard opens when your role may see the data behind it. Ask an administrator for a role if you need one.</x-ds.empty-state>
        @else
            <ul class="rp-catalogue">
                @foreach ($dashboards as $d)
                    <li>
                        <a href="{{ route('dashboards.show', $d['key']) }}">{{ $d['label'] }}</a>
                        @if ($d['mine'])<x-ds.badge tone="info">For your role</x-ds.badge>@endif
                        <p>{{ $d['lead'] }}</p>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-account-layout>
