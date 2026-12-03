{{--
  The header of the sign-in, password, verification and legal pages, and of the standalone 500 and 503 pages. No account, no switcher and no bell here: these pages are
  about getting in, and the 500 and 503 pages must read no session and no database.
--}}
<x-dot.header class="ds-header" brand-href="{{ url('/') }}" brand-label="Dot Assets, home" menu-label="Open menu" drawer-title="Menu"
    :nav="[['label' => 'Home', 'href' => url('/')]]">
    <x-slot:brand>@include('layouts.partials.brand')</x-slot:brand>
    <x-slot:tools><x-ds.theme-toggle class="ds-hide-md" /></x-slot:tools>
    <x-slot:drawer-after><nav class="dh-dnav" aria-label="Preferences"><ul><li><x-ds.theme-toggle variant="menu" /></li></ul></nav></x-slot:drawer-after>
</x-dot.header>
