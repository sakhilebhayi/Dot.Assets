<x-mail::message>
# Confirm it is you

Hello {{ \App\Notifications\AssetsNotification::plain($name) }}, someone signed in to Dot.Assets with your InfoDot account, and an account here already uses this email address. To connect the two, enter this code on the page that is open:

<x-mail::panel>
{{ $code }}
</x-mail::panel>

It works for {{ $minutes }} minutes and only once. Your Dot.Assets password and your data are not changed by this.

If this was not you, ignore this message: nothing is connected unless the code is entered.

Dot.Assets
</x-mail::message>
