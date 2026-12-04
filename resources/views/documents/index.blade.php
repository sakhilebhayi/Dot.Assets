<x-account-layout>
    <x-slot:title>Documents</x-slot:title>
    <x-slot:heading>Documents</x-slot:heading>
    <x-slot:lead>Every document attached to something you may see. A document is only as visible as the thing it belongs to, and a changed file is kept as a new version beside the old ones.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('documents')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <form method="GET" action="{{ route('documents.index') }}" class="rg-filters" role="search" aria-label="Find a document">
            <x-ds.input label="Search" name="q" :value="$q" type="search" maxlength="80" hint="Title or file name." />
            <x-ds.select label="Belongs to" name="type" :options="\App\Services\Documents\DocumentSubjects::options()" placeholder="Anything" :selected="$type" />
            <x-ds.select label="Category" name="category" :options="\App\Services\Documents\Documents::CATEGORIES" placeholder="Any category" :selected="$category" />
            <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="search">Find</x-ds.button></div>
        </form>

        @if ($documents->isEmpty())
            <x-ds.empty-state title="No document here" icon="list">{{ $q !== '' || $type || $category ? 'Nothing matches. Clear a filter and try again.' : 'Attach a document to an asset, a contract, a change, an incident or any of the other things below, and it is listed here.' }}</x-ds.empty-state>
        @else
            <x-ds.table caption="Documents, newest first">
                <x-slot:head><tr><th scope="col">Document</th><th scope="col">Belongs to</th><th scope="col">Category</th><th scope="col" class="is-num">Version</th><th scope="col">Added</th></tr></x-slot:head>
                @foreach ($documents as $d)
                    @php($subject = $subjects[$d->subject_type.':'.$d->subject_id])
                    <tr>
                        <td data-label="Document"><a href="{{ route('documents.show', $d) }}">{{ $d->title ?: $d->original_name }}</a><span class="rg-sub">{{ $d->original_name }}, {{ number_format($d->size_bytes / 1024) }} KB</span></td>
                        <td data-label="Belongs to">{{ \App\Services\Documents\DocumentSubjects::label($d->subject_type) }} <a href="{{ \App\Services\Documents\DocumentSubjects::url($d->subject_type, $subject) }}">{{ \App\Services\Documents\DocumentSubjects::reference($d->subject_type, $subject) }}</a></td>
                        <td data-label="Category">{{ \App\Services\Documents\Documents::CATEGORIES[$d->category] ?? 'Other' }}</td>
                        <td data-label="Version" class="is-num rg-code">{{ $d->version }}</td>
                        <td data-label="Added" class="rg-code">{{ $d->created_at->setTimezone(config('app.timezone'))->format('j M Y') }} <span class="rg-sub">{{ $d->uploader?->name }}</span></td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$documents" />
            @if ($capped)<p class="ds-muted">Only the newest documents are searched. Narrow the search to reach older ones.</p>@endif
        @endif

        @if ($canUpload)
            <x-ds.panel title="Attach a document">
                <form method="POST" action="{{ route('documents.store') }}" enctype="multipart/form-data" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.select label="It belongs to" name="type" id="new-type" required :options="\App\Services\Documents\DocumentSubjects::options()" :selected="old('type', 'asset')" />
                        <x-ds.input label="Its number or reference" name="reference" id="new-reference" required maxlength="60" hint="An asset number, EX-000012, INC-000003, CHG-000004 and so on. A verification record is VR- and its number." />
                        <x-ds.input label="File" name="file" id="new-file" type="file" required accept=".pdf,.docx,.xlsx,image/jpeg,image/png,image/webp" hint="PDF, Word (.docx), Excel (.xlsx) or a picture, up to 15 MB. Files with macros are refused." />
                        <x-ds.input label="Title" name="title" id="new-title" maxlength="160" hint="Optional. The file name is used when empty." />
                        <x-ds.select label="Category" name="category" id="new-category" :options="\App\Services\Documents\Documents::CATEGORIES" :selected="old('category', 'other')" />
                    </div>
                    <x-ds.textarea label="Notes" name="notes" id="new-notes" rows="2" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="upload">Attach it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
