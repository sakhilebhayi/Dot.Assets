{{--
  ds.table: a real <table>. Props: caption=null (printed above, and the table's name), stack=true (under 40rem every row becomes a labelled block: give each <td> a data-label), numeric columns take class="is-num".
  Slots: head (the <tr> of <th scope="col">), default (the <tr> rows). Wrap-scrolls sideways when it cannot stack; the wrapper is a named region only when there is a caption to name it (a region with no name is not a landmark), and is keyboard-focusable either way so it can be scrolled.
--}}
@props(['caption' => null, 'stack' => true])
<div class="ds-table-wrap" tabindex="0" @if ($caption) role="region" aria-label="{{ $caption }}" @endif>
    <table {{ $attributes->class(['ds-table', 'ds-table--stack' => $stack]) }}>
        @if ($caption)<caption>{{ $caption }}</caption>@endif
        @isset($head)<thead>{{ $head }}</thead>@endisset
        <tbody>{{ $slot }}</tbody>
    </table>
</div>
