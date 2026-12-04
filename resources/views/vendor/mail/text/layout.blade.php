{!! strip_tags($header ?? '') !!}

{{-- EA-8 E-1: AssetsNotification::plain() escapes Markdown marks for the HTML part; the plain-text part must show the words as written. --}}
{{-- Round 3 review: a heading mark (# Hello,) is Markdown for the HTML part and noise in plain text. Real headings are unescaped; marks inside what a person wrote are escaped (\#), so stripping runs before unescaping. --}}
{!! \App\Notifications\AssetsNotification::unescapeMarkdown(\App\Notifications\AssetsNotification::textLinks(preg_replace('/^[ \t]*#{1,6}[ \t]+/m', '', strip_tags($slot)))) !!}
@isset($subcopy)

{!! \App\Notifications\AssetsNotification::textLinks(strip_tags($subcopy)) !!}
@endisset

{!! strip_tags($footer ?? '') !!}
