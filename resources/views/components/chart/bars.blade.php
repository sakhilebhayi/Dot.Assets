{{--
  chart.bars: a horizontal bar chart that is also its own table. Every bar is a row of words (label, bar, number), so colour is never the only encoding and a screen reader reads a list; the same figures are
  offered as a table beneath it. The bars are SVG shapes sized by attributes (no inline style, no script, so the nonce policy needs nothing). Scales to the largest value; a zero has no bar.
  Props: title (required), rows (required: list of ['label', 'value' (number, scales the bar), 'shown' (text)]), unit='Rows' (the number's name), group='' (the label's name), level=3,
         table=true (false only where the page prints the same figures as a table right beside the chart, so they are not given twice).
--}}
@props(['title', 'rows', 'unit' => 'Rows', 'group' => '', 'level' => 3, 'table' => true])
@php
    $rows = array_values($rows);
    $max = max(1.0, (float) collect($rows)->map(fn ($r) => abs((float) $r['value']))->max());
    $id = 'ch-'.substr(md5($title.$unit.$group), 0, 8);
    $tag = 'h'.max(2, min(6, (int) $level));
@endphp
<figure {{ $attributes->class('chart') }}>
    <{{ $tag }} class="chart__title" id="{{ $id }}-t">{{ $title }}</{{ $tag }}>
    @if ($rows === [])
        <p class="ds-muted chart__empty">Nothing to show yet: there are no rows behind this.</p>
    @else
        <ul class="chart__rows" aria-labelledby="{{ $id }}-t">
            @foreach ($rows as $row)
                @php($width = abs((float) $row['value']) > 0 ? max(1.5, round(abs((float) $row['value']) / $max * 100, 1)) : 0)
                <li class="chart__row">
                    <span class="chart__label">{{ $row['label'] }}</span>
                    <svg class="chart__bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="chart__track" width="100" height="10"/><rect class="chart__fill" width="{{ $width }}" height="10"/></svg>
                    <span class="chart__value">{{ $row['shown'] }}</span>
                </li>
            @endforeach
        </ul>
        @if ($table)
        <details class="chart__table">
            <summary>Show these figures as a table</summary>
            <x-ds.table :caption="$title" :stack="false">
                <x-slot:head><tr><th scope="col">{{ $group !== '' ? $group : 'Group' }}</th><th scope="col" class="is-num">{{ $unit }}</th></tr></x-slot:head>
                @foreach ($rows as $row)
                    <tr><th scope="row">{{ $row['label'] }}</th><td class="is-num rg-code">{{ $row['shown'] }}</td></tr>
                @endforeach
            </x-ds.table>
        </details>
        @endif
    @endif
</figure>
