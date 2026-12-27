<x-auth-layout>
    <x-slot:title>Stop {{ $category === 'alerts' ? 'heads-up e-mails' : 'e-mails' }}?</x-slot:title>
    <x-slot:heading>Stop {{ $category === 'alerts' ? 'heads-up e-mails' : 'e-mails' }}?</x-slot:heading>
    <x-slot:lead>Dot.Assets will stop e-mailing you {{ $category === 'alerts' ? 'heads-ups' : 'notices' }}. Anything that needs you still shows in the app. Nothing changes until you press the button.</x-slot:lead>
    <form method="POST" action="{{ $action }}">
        <x-ds.button type="submit">Stop the e-mails</x-ds.button>
    </form>
    <p><a href="{{ route('home') }}">Keep them and go to Dot.Assets</a></p>
</x-auth-layout>
