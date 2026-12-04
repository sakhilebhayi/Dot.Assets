@if ($canView)
    <x-ds.panel :title="'Documents ('.$documents->count().')'" id="documents">
        @error('documents')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @if ($documents->isEmpty())
            <p class="ds-muted">Nothing is attached yet. PDF, Word (.docx), Excel (.xlsx) and picture files can be attached.</p>
        @else
            <ul class="rc-history" aria-label="Documents of this {{ strtolower(\App\Services\Documents\DocumentSubjects::label($type)) }}">
                @foreach ($documents as $d)
                    <li><a href="{{ route('documents.show', $d) }}">{{ $d->title ?: $d->original_name }}</a> <x-ds.badge tone="neutral">{{ \App\Services\Documents\Documents::CATEGORIES[$d->category] ?? 'Other' }}</x-ds.badge>
                        <span class="rg-sub">Version {{ $d->version }}, {{ number_format($d->size_bytes / 1024, $d->size_bytes > 1048576 ? 1 : 0) }} KB, added {{ $d->created_at->setTimezone(config('app.timezone'))->format('j M Y') }} by {{ $d->uploader?->name ?? 'unknown' }}</span></li>
                @endforeach
            </ul>
        @endif
        @if ($canUpload)
            <form method="POST" action="{{ route('documents.store') }}" enctype="multipart/form-data" class="rg-form">
                @csrf
                <input type="hidden" name="type" value="{{ $type }}">
                <input type="hidden" name="subject_id" value="{{ $subject->getKey() }}">
                <div class="rg-grid">
                    <x-ds.input label="Attach a file" name="file" id="doc-file-{{ $type }}" type="file" required accept=".pdf,.docx,.xlsx,image/jpeg,image/png,image/webp" hint="PDF, Word (.docx), Excel (.xlsx) or a picture, up to 15 MB." />
                    <x-ds.input label="Title" name="title" id="doc-title-{{ $type }}" maxlength="160" hint="Optional. The file name is used when empty." />
                    <x-ds.select label="Category" name="category" id="doc-category-{{ $type }}" :options="\App\Services\Documents\Documents::CATEGORIES" selected="other" />
                </div>
                <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="upload">Attach</x-ds.button></div>
            </form>
        @endif
    </x-ds.panel>
@endif
