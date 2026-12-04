<x-account-layout>
    <x-slot:title>{{ $document->title ?: $document->original_name }}</x-slot:title>
    <x-slot:heading>{{ $document->title ?: $document->original_name }}</x-slot:heading>
    <x-slot:lead>{{ \App\Services\Documents\DocumentSubjects::label($type) }} {{ $subjectReference }}</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('documents.index')">All documents</x-ds.button>
        <x-ds.button variant="quiet" icon="arrow-right" :href="$subjectUrl">Open {{ $subjectReference }}</x-ds.button>
    </x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('documents')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        @if ($document->removed_at)
            <x-ds.alert tone="cau" title="This document is removed">Removed {{ $document->removed_at->setTimezone(config('app.timezone'))->format('j M Y') }}. Reason: {{ $document->removed_reason }}</x-ds.alert>
        @elseif ($document->superseded_at)
            <x-ds.alert tone="cau" title="This is an older version">A newer version exists. Open the list below to find it.</x-ds.alert>
        @endif

        <dl class="rg-facts">
            <div><dt>Category</dt><dd>{{ \App\Services\Documents\Documents::CATEGORIES[$document->category] ?? 'Other' }}</dd></div>
            <div><dt>Version</dt><dd class="is-num">{{ $document->version }}</dd></div>
            <div><dt>File</dt><dd>{{ $document->original_name }}</dd></div>
            <div><dt>Size</dt><dd class="is-num">{{ number_format($document->size_bytes / 1024) }} KB</dd></div>
            <div><dt>Added</dt><dd>{{ $document->created_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }} by {{ $document->uploader?->name ?? 'unknown' }}</dd></div>
            <div><dt>Checksum (SHA-256)</dt><dd class="rg-code" style="word-break: break-all">{{ $document->sha256 }}</dd></div>
        </dl>
        @if ($document->notes)<x-ds.panel title="Notes"><p style="white-space: pre-line">{{ $document->notes }}</p></x-ds.panel>@endif

        @unless ($document->removed_at)
            <p><x-ds.button icon="download" :href="$documents->signedUrl($document)">Download this version</x-ds.button> <span class="ds-muted">The link works for ten minutes, only while you are signed in.</span></p>
        @endunless

        <x-ds.panel title="Versions">
            <x-ds.table caption="Versions of this document, newest first">
                <x-slot:head><tr><th scope="col" class="is-num">Version</th><th scope="col">Added</th><th scope="col">By</th><th scope="col">Notes</th><th scope="col"><span class="ds-visually-hidden">Open</span></th></tr></x-slot:head>
                @foreach ($versions as $v)
                    <tr>
                        <td data-label="Version" class="is-num rg-code">{{ $v->version }}@if ($v->superseded_at === null && $v->removed_at === null) <x-ds.badge tone="pos">Current</x-ds.badge>@endif</td>
                        <td data-label="Added" class="rg-code">{{ $v->created_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}</td>
                        <td data-label="By">{{ $v->uploader?->name }}</td>
                        <td data-label="Notes">{{ $v->notes }}</td>
                        <td data-label="Open"><a href="{{ route('documents.show', $v) }}">{{ $v->is($document) ? 'This one' : 'Open' }}</a></td>
                    </tr>
                @endforeach
            </x-ds.table>
        </x-ds.panel>

        @if ($canUpload)
            <x-ds.panel title="Send a new version">
                <form method="POST" action="{{ route('documents.version', $document) }}" enctype="multipart/form-data" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.input label="File" name="file" type="file" required accept=".pdf,.docx,.xlsx,image/jpeg,image/png,image/webp" hint="The older versions are kept." />
                        <x-ds.input label="What changed" name="notes" maxlength="500" />
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="upload">Save as version {{ $document->version + 1 }}</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($canRemove)
            <x-ds.panel title="Remove this document">
                <form method="POST" action="{{ route('documents.remove', $document) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why" name="reason" required maxlength="300" hint="Every version is hidden. The files are kept until the retention period set by the owner ends (never, until one is set)." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="danger" icon="ban">Remove it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <x-ds.panel title="History">
            @if ($history->isEmpty())
                <p class="ds-muted">Nothing is recorded yet.</p>
            @else
                <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}</span> {{ str_replace('document.', '', $h->action) }}@if ($h->reason): {{ $h->reason }}@endif</li>@endforeach</ol>
            @endif
        </x-ds.panel>
    </div>
</x-account-layout>
