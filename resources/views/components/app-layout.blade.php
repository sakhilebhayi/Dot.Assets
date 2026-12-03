{{--
  <x-app-layout>: the one page shell of Dot.Assets. Header (shared dot-ui), optional navigation rail, one <main id="main">, footer, toast region.
  Props:   robots=null ('noindex' in the signed-in area), contained=true (wrap the page in the container), rail=false (true: the signed-in desk with its navigation rail).
  Slots:   title (REQUIRED, unique per page: the <title>, "Title | Dot.Assets"), description, heading (the page's one <h1>), lead (one sentence under it), actions (buttons right of the heading),
           banner (a full-width <x-ds.alert banner>), head (extra <head> content), scripts (end of <body>), default (the page).
--}}
@props(['robots' => null, 'contained' => true, 'rail' => false])
@php
    $viewer = \App\Support\Navigation::viewer();
    $items = \App\Support\Navigation::desk();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dot-roboto" data-dh-theme-class="dark" data-dh-theme-key="assets-theme" data-dh-theme-default="system">
<head>
    @include('layouts.partials.head', ['title' => $title ?? null, 'description' => $description ?? null, 'robots' => $robots, 'dotUiSwitcher' => $rail])
    @isset($head){{ $head }}@endisset
    @livewireStyles(['nonce' => csp_nonce()])
</head>
<body class="ds-ctx-{{ $rail ? 'desk' : 'public' }}">
    <a class="ds-skip" href="#main">Skip to main content</a>
    <div class="ds-app">
        <div>
            @include('layouts.partials.app-header', ['viewer' => $viewer, 'switcher' => $rail])
            <div class="ds-banners"><x-banner />
                @isset($banner){{ $banner }}@endisset
                @if (session('warning'))<x-ds.alert tone="cau" banner>{{ session('warning') }}</x-ds.alert>
@endif
            </div>
            @if ($rail)
                <div class="ds-container ds-account">
                    <aside class="ds-account__rail"><nav class="ds-rail__nav" aria-label="Desk">@include('layouts.partials.desk-rail', ['items' => $items])</nav></aside>
                    <div style="min-width: 0;">
                        <main id="main" class="ds-main" tabindex="-1">
                            @isset($heading)
                                <x-ds.page-header :title="html_entity_decode((string) $heading, ENT_QUOTES | ENT_HTML5)" :lead="isset($lead) ? html_entity_decode((string) $lead, ENT_QUOTES | ENT_HTML5) : null">
                                    @isset($actions)<x-slot:actions>{{ $actions }}</x-slot:actions>
@endisset
                                </x-ds.page-header>
                            @endisset
                            {{ $slot }}
                        </main>
                    </div>
                </div>
            @else
                <main id="main" class="ds-main" tabindex="-1">
                    @if ($contained)<div class="ds-container">@endif
                        @isset($heading)
                            <x-ds.page-header :title="html_entity_decode((string) $heading, ENT_QUOTES | ENT_HTML5)" :lead="isset($lead) ? html_entity_decode((string) $lead, ENT_QUOTES | ENT_HTML5) : null">
                                @isset($actions)<x-slot:actions>{{ $actions }}</x-slot:actions>
@endisset
                            </x-ds.page-header>
                        @endisset
                        {{ $slot }}
                    @if ($contained)</div>@endif
                </main>
            @endif
        </div>
        @include('layouts.partials.app-footer', ['viewer' => $viewer])
    </div>
    <x-ds.toasts />
    @isset($scripts){{ $scripts }}@endisset
    @stack('modals')
    @livewireScripts(['nonce' => csp_nonce()])
</body>
</html>
