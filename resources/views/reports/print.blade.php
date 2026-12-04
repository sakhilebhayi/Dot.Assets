<x-account-layout>
    <x-slot:title>{{ $definition->label() }}</x-slot:title>
    <x-slot:heading>{{ $definition->label() }}</x-slot:heading>
    <x-slot:lead>Printed {{ $at->format('j M Y, H:i') }} by {{ $user->name }}@if ($filters !== []). {{ implode('; ', $filters) }}@endif</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('reports.show', ['report' => $definition->key()] + $spec->toQuery())">Back to the report</x-ds.button>
    </x-slot:actions>

    <div class="rg-page rp-print">
        <p class="rp-print__hint" data-print-hint>Use your browser's print command (Ctrl or Command + P). The menu and buttons do not print.</p>
        @if ($grouped !== null)
            <x-ds.table :caption="$definition->label().', by '.strtolower($grouped['label'])" :stack="false">
                <x-slot:head><tr><th scope="col">{{ $grouped['label'] }}</th><th scope="col" class="is-num">Rows</th>@foreach ($grouped['headers'] as $h)<th scope="col" class="is-num">{{ $h }}</th>@endforeach</tr></x-slot:head>
                @foreach ($grouped['rows'] as $row)
                    <tr><td>{{ $row['label'] }}</td><td class="is-num rg-code">{{ number_format($row['count'], 0, '.', ' ') }}</td>@foreach ($row['sums'] as $sum)<td class="is-num rg-code">{{ $sum }}</td>@endforeach</tr>
                @endforeach
            </x-ds.table>
        @elseif ($rows === [])
            <p>No rows match.</p>
        @else
            <x-ds.table :caption="$definition->label()" :stack="false">
                <x-slot:head><tr>@foreach ($headers as $h)<th scope="col">{{ $h }}</th>@endforeach</tr></x-slot:head>
                @foreach ($rows as $cells)
                    <tr>@foreach ($cells as $i => $cell)<td @class(['is-num rg-code' => is_int($cell) || is_float($cell)])>{{ is_float($cell) ? number_format($cell, 2, '.', ' ') : $cell }}</td>@endforeach</tr>
                @endforeach
            </x-ds.table>
            @if ($totals['count'] > $cap)<p class="rg-summary">The first {{ number_format($cap, 0, '.', ' ') }} of {{ number_format($totals['count'], 0, '.', ' ') }} rows are shown. Export the report for the rest.</p>@endif
        @endif
    </div>
</x-account-layout>
