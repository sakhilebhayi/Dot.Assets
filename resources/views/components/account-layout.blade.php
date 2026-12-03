{{-- The signed-in desk (navigation rail). Jetstream pages (profile, teams, API tokens) use it. Slots: those of the app layout. --}}
@props(['robots' => 'noindex'])
<x-app-layout :robots="$robots" :rail="true">
    <x-slot:title>{{ $title ?? '' }}</x-slot:title>
    <x-slot:heading>{{ $heading ?? '' }}</x-slot:heading>
    @if (isset($lead))
        <x-slot:lead>{{ $lead }}</x-slot:lead>
    @endif
    @if (isset($actions))
        <x-slot:actions>{{ $actions }}</x-slot:actions>
    @endif
    {{ $slot }}
</x-app-layout>
