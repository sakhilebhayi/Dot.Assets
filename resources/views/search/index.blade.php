<x-account-layout>
    <x-slot:title>Search</x-slot:title>
    <x-slot:heading>Search</x-slot:heading>
    <x-slot:lead>Asset number, barcode, serial number, RFID tag, a word from a description, a location, a cost centre or a responsible person, a support call, a reconciliation case, a verification project or a document. You only find what your role lets you see.</x-slot:lead>

    <div class="rg-page">
        <form method="GET" action="{{ route('search.index') }}" role="search" class="rg-filters" aria-label="Search the platform">
            <x-ds.input label="Search for" name="q" id="q" type="search" :value="$q" maxlength="80" autofocus autocomplete="off" enterkeyhint="search" />
            <input type="hidden" name="go" value="0">
            <div class="rg-form__buttons"><x-ds.button type="submit" icon="search">Search</x-ds.button></div>
        </form>

        @if ($q === '')
            <x-ds.empty-state title="Type something to look for" icon="search">Searching for an asset number or barcode that names one asset opens that asset straight away.</x-ds.empty-state>
        @elseif ($short)
            <x-ds.alert tone="cau" title="A little more, please">Type at least {{ $min }} characters.</x-ds.alert>
        @elseif ($groups === [])
            <x-ds.empty-state title="Nothing found for “{{ $q }}”" icon="search">Check the spelling, or try part of the number. Things your role does not cover are not searched.</x-ds.empty-state>
        @else
            <p class="ds-muted" role="status">{{ collect($groups)->sum(fn ($g) => count($g['items'])) }} results for “{{ $q }}”.</p>
            @foreach ($groups as $g)
                <x-ds.panel :title="$g['label']">
                    <ul class="rc-history" aria-label="{{ $g['label'] }}">
                        @foreach ($g['items'] as $item)
                            <li><a href="{{ $item['url'] }}">{{ $item['title'] }}</a>@if ($item['matched']) <x-ds.badge tone="neutral">{{ $item['matched'] }}</x-ds.badge>@endif @if ($item['meta'])<span class="rg-sub">{{ $item['meta'] }}</span>@endif</li>
                        @endforeach
                    </ul>
                    @if ($g['more'])<p><a href="{{ $g['more'] }}">See everything that matches in {{ strtolower($g['label']) }}</a></p>@endif
                </x-ds.panel>
            @endforeach
        @endif
    </div>
</x-account-layout>
