{{-- The one header of the platform (shared dot-ui). Variables: $viewer (App\Support\Navigation::viewer()), $switcher (true in the signed-in area only: it never asks InfoDot on a public page). --}}
@php
    $user = $viewer['user'];
@endphp
<x-dot.header class="ds-header" brand-href="{{ url('/') }}" brand-label="Dot Assets, home" :nav="\App\Support\HeaderNav::primary($viewer)" :account="\App\Support\HeaderNav::account($viewer)" :guest="$user ? null : \App\Support\HeaderNav::guest()"
    nav-label="Primary" menu-label="Open menu" drawer-title="Menu">
    <x-slot:brand>@include('layouts.partials.brand')</x-slot:brand>
    <x-slot:tools>
        @unless ($user)<x-ds.theme-toggle class="ds-hide-md" />@endunless
        @if ($user && ($switcher ?? false))<x-dot.switcher platform="assets" :company="\App\Support\Navigation::switcherCompany($user)" :company-name="$user->currentTeam?->name" logos="/dot-ui/img/platforms" />@endif
    </x-slot:tools>
    @unless ($user)
        <x-slot:drawer-after><nav class="dh-dnav" aria-label="Preferences"><ul><li><x-ds.theme-toggle variant="menu" /></li></ul></nav><p class="ds-drawer-note">Accounts come from InfoDot. Sign in to work with the asset register.</p></x-slot:drawer-after>
    @endunless
</x-dot.header>
@if ($label = \App\Support\Shell::testModeLabel())
<div class="ds-util">
    <div class="ds-container ds-util__row">
        <div class="ds-util__loc"></div>
        <div class="ds-util__test"><x-ds.badge tone="cau" icon="alert-triangle">{{ $label }}</x-ds.badge></div>
    </div>
</div>
@endif
