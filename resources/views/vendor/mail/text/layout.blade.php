{!! strip_tags($header ?? '') !!}

{{-- EA-8 E-1: AssetsNotification::plain() escapes Markdown marks for the HTML part; the plain-text part must show the words as written. --}}
{!! \App\Notifications\AssetsNotification::unescapeMarkdown(strip_tags($slot)) !!}
@isset($subcopy)

{!! strip_tags($subcopy) !!}
@endisset

{!! strip_tags($footer ?? '') !!}
