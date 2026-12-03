@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Imports</x-slot:title>
    <x-slot:heading>Imports</x-slot:heading>
    <x-slot:lead>Bring an existing register in from Excel or CSV. Every file is checked first, a second person approves it, and it goes in whole or not at all.</x-slot:lead>
    <x-slot:actions>@if ($canUpload)<x-ds.button icon="upload" :href="route('imports.create')">Upload a file</x-ds.button>@endif</x-slot:actions>

    <div class="rg-page">
        <nav class="rg-tabs" aria-label="Show imports">
            <a href="{{ route('imports.index') }}" @if ($status === null) aria-current="page" @endif>All</a>
            @foreach ($statuses as $s)
                <a href="{{ route('imports.index', ['status' => $s->value]) }}" @if ($status === $s) aria-current="page" @endif>{{ $s->label() }}</a>
            @endforeach
        </nav>

        @if ($batches->isEmpty())
            <x-ds.empty-state title="{{ $status ? 'No imports '.mb_strtolower($status->label()) : 'No imports yet' }}" icon="upload">
                @if ($status)
                    Choose another state above, or show all of them.
                @else
                    Upload a CSV or Excel file of assets, locations, cost centres, custodians or the finance system's fixed-asset register.
                    @if ($canUpload)<x-ds.button class="rg-empty-action" icon="upload" :href="route('imports.create')">Upload a file</x-ds.button>@endif
                @endif
            </x-ds.empty-state>
        @else
            <x-ds.table caption="Imports, newest first">
                <x-slot:head><tr><th scope="col" class="is-num">No.</th><th scope="col">File</th><th scope="col">Contains</th><th scope="col">State</th><th scope="col" class="is-num">Rows</th><th scope="col" class="is-num">Errors</th><th scope="col">Uploaded</th></tr></x-slot:head>
                @foreach ($batches as $b)
                    <tr>
                        <td data-label="No." class="is-num rg-code">{{ $b->id }}</td>
                        <td data-label="File"><a href="{{ route('imports.show', $b) }}">{{ $b->original_name }}</a></td>
                        <td data-label="Contains">{{ $b->kind->label() }}</td>
                        <td data-label="State"><x-ds.badge :tone="$b->status->tone()">{{ $b->status->label() }}</x-ds.badge></td>
                        <td data-label="Rows" class="is-num rg-code">{{ number_format($b->total_rows) }}</td>
                        <td data-label="Errors" class="is-num rg-code">{{ number_format($b->error_rows) }}</td>
                        <td data-label="Uploaded">{{ $b->uploader?->name ?? 'Unknown' }}<span class="rg-sub"><time datetime="{{ $b->created_at->toIso8601String() }}">{{ $b->created_at->setTimezone($tz)->format('j M Y, H:i') }}</time></span></td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$batches" />
        @endif
    </div>
</x-account-layout>
