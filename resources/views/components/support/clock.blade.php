{{--
  support.clock: one service-level clock as a readout: a lamp, the state in words, and the time left or overdue in working minutes. Props: name, clock (['state', 'minutes']), due=null.
--}}
@props(['name', 'clock', 'due' => null])
@php
    $tone = \App\Support\SupportView::tone($clock['state']);
    $minutes = $clock['minutes'];
@endphp
<div class="sp-clock">
    <span class="sp-clock__name">{{ $name }}</span>
    <span class="sp-clock__state"><span class="sp-lamp" data-tone="{{ $tone }}" aria-hidden="true"></span>{{ \App\Support\SupportView::word($clock['state']) }}</span>
    @if ($minutes !== null)
        <span class="sp-clock__figure">{{ $minutes < 0 ? 'Overdue by ' : '' }}{{ \App\Support\SupportView::duration($minutes) }}{{ $minutes < 0 ? '' : ' left' }}</span>
    @endif
    @if ($due)<span class="sp-clock__note">Due {{ $due->setTimezone(config('app.timezone'))->format('j M, H:i') }}</span>@endif
</div>
