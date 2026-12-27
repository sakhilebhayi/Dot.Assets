{!! strip_tags($header ?? '') !!}

{{-- EA-8 E-1: AssetsNotification::plain() escapes Markdown marks for the HTML part; the plain-text part must show the words as written. --}}
{{-- Round 3 review: a heading mark (# Hello,) is Markdown for the HTML part and noise in plain text. Real headings are unescaped; marks inside what a person wrote are escaped (\#), so stripping runs before unescaping. --}}
{!! \App\Notifications\AssetsNotification::unescapeMarkdown(\App\Notifications\AssetsNotification::textLinks(preg_replace('/^[ \t]*#{1,6}[ \t]+/m', '', strip_tags($slot)))) !!}
{{-- Round 4: the subcopy only repeats the button's address ("trouble clicking...") and the plain text already shows "Label: address", so it is left out here. --}}

{!! strip_tags($footer ?? '') !!}
