{!! strip_tags($header ?? '') !!}

{{-- EA-8 E-1: AssetsNotification::plain() escapes Markdown marks for the HTML part; the plain-text part must show the words as written. --}}
{!! \App\Notifications\AssetsNotification::unescapeMarkdown(\App\Notifications\AssetsNotification::textLinks(strip_tags($slot))) !!}
@isset($subcopy)

{!! \App\Notifications\AssetsNotification::textLinks(strip_tags($subcopy)) !!}
@endisset

{!! strip_tags($footer ?? '') !!}
