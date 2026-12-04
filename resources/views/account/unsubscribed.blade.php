<x-auth-layout>
    <x-slot:title>You are unsubscribed</x-slot:title>
    <x-slot:heading>You are unsubscribed</x-slot:heading>
    <x-slot:lead>Dot.Assets will no longer e-mail you {{ $category === 'alerts' ? 'heads-ups' : 'notices' }}. Anything that needs you still shows in the app.</x-slot:lead>
    <p><a href="{{ route('home') }}">Go to Dot.Assets</a></p>
</x-auth-layout>
