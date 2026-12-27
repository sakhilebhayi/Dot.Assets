{{-- Navigation links for the rail. Variables: $items (App\Support\Navigation list, each with a 'group'). Renders <a> elements inside labelled groups; the caller supplies the nav wrapper. --}}
@php $open = null; @endphp
@foreach ($items as $item)
    @php
        $r = \App\Support\Shell::first(array_merge([$item['route']], $item['alt'] ?? []));
        $current = request()->routeIs(...$item['match']);
        $group = $item['group'] ?? null;
    @endphp
    @if ($group !== $open)
        @if ($open !== null)</div>@endif
        @php $open = $group; @endphp
        @if ($group !== null)<div class="ds-rail__section" role="group" aria-label="{{ $group }}">@if ($group !== 'Overview')<span class="ds-rail__sectionlabel" aria-hidden="true">{{ $group }}</span>@endif
        @endif
    @endif
    <a href="{{ $r['url'] }}" @if ($current) aria-current="page" @endif @if ($r['url'] === '#') data-pending-route="{{ $r['name'] }}" @endif>
        <x-ds.icon :name="$item['icon']" :size="20" /><span>{{ $item['label'] }}</span>
    </a>
@endforeach
@if ($open !== null)</div>@endif
