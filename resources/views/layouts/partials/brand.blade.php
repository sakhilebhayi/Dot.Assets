{{-- The Dot.Assets mark and live-type wordmark, inside the shared header's brand link (<a class="dh-brand">, which carries the accessible name). --}}
<img class="ds-logo__mark" src="{{ asset('images/assets-mark.svg') }}" alt="" width="44" height="44">
@if ($word ?? true)<span class="dh-brand__name"><span class="ds-logo__word" aria-hidden="true"><span class="ds-logo__dot">dot</span><span class="ds-logo__stop"></span><span class="ds-logo__assets">assets</span></span></span>@endif
