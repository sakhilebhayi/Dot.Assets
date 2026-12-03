{{--
  Shared <head> for every layout. Variables: $title (the page's own name; the app name is appended), $description, $robots ('noindex' for signed-in areas),
  $dotUiSwitcher (default false; true in the signed-in area), $dotUi (default true).
  Roboto and the shared header come from this site's own public/dot-ui (no CDN). dot-theme-boot.min.js (an external file, so no inline script) puts class "dark" (and data-theme)
  on <html> before first paint from the saved choice (key assets-theme), else the system's.
--}}
@php
    $appName = config('app.name', 'Dot.Assets');
    // A slot arrives already escaped; decode it once so the single {{ }} below does not escape an ampersand twice.
    $plainTitle = trim(html_entity_decode(strip_tags((string) ($title ?? '')), ENT_QUOTES | ENT_HTML5));
    $fullTitle = $plainTitle !== '' ? $plainTitle.' | '.$appName : $appName;
    $plainDescription = trim(html_entity_decode(strip_tags((string) ($description ?? '')), ENT_QUOTES | ENT_HTML5));
@endphp
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="{{ \App\Support\Shell::THEME_COLOR_LIGHT }}" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="{{ \App\Support\Shell::THEME_COLOR_DARK }}" media="(prefers-color-scheme: dark)">
@if ($plainDescription !== '')<meta name="description" content="{{ $plainDescription }}">@endif
@if (! empty($robots))<meta name="robots" content="{{ $robots }}">@endif
<title>{{ $fullTitle }}</title>
<link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
@include('layouts.partials.dot-assets', ['header' => $dotUi ?? true])
@vite(['resources/css/app.css', 'resources/js/app.js'])
@include('layouts.partials.dot-scripts', ['header' => $dotUi ?? true, 'attach' => false])
