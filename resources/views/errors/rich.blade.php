{{--
  errors.rich: an error page drawn inside the app layout, for the errors where the person still has a session (403, 404, 419, 429). Called by <x-error-layout :rich="true">,
  which falls back to the standalone page if this view throws. Variables: $code, $heading, $message, $hint, $actions (slot or null).
  The label (code, what happened, the way out) is the page.
--}}
@php($signedIn = (bool) \App\Support\Navigation::viewer()['user'])
<x-app-layout robots="noindex" :contained="true" :rail="$signedIn">
    <x-slot:title>{{ $heading }}</x-slot:title>
    <section class="ds-err" aria-labelledby="err-h">
        <div class="ds-label ds-err__label">
            <div class="ds-label__main">
                <span class="ds-label__from">Error {{ $code }}</span>
                <p class="ds-error-code" aria-hidden="true">{{ $code }}</p>
                <h1 id="err-h">{{ $heading }}</h1>
            </div>
            <div class="ds-label__perf" aria-hidden="true"></div>
            <div class="ds-auth__body">
                <p>{{ $message }}</p>
                @if ($hint)<p class="ds-muted">{{ $hint }}</p>@endif
                <div class="ds-page-header__actions">
                    @if (isset($actions) && trim((string) $actions) !== ''){{ $actions }}@else
                        {{-- One clear way out: signed in, back to the overview (the rail is beside the page); signed out, sign in, with the home page as the quiet second choice. --}}
                        @if ($signedIn)
                            <x-ds.button :href="assets_route('dashboard')" icon="home">Back to the overview</x-ds.button>
                        @else
                            <x-ds.button :href="\App\Support\CentralSignIn::login()">Sign in</x-ds.button>
                            <x-ds.button :href="url('/')" variant="quiet" icon="home">Back to the home page</x-ds.button>
                        @endif
                    @endif
                </div>
            </div>
        </div>
        <p class="ds-error-eco">Dot.Assets is part of <a href="{{ config('ecosystem.platforms.infodot.url', 'https://infodot.co.za') }}">InfoDot and the rest of the Dot Ecosystem</a>. If this keeps happening, tell the person who sent you the link.</p>
    </section>
</x-app-layout>
