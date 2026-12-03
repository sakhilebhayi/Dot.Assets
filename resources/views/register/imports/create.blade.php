<x-account-layout>
    <x-slot:title>Upload a file</x-slot:title>
    <x-slot:heading>Upload a file</x-slot:heading>
    <x-slot:lead>Nothing is imported by uploading. You will say which column is which, see every problem the file has, and someone else has to approve it.</x-slot:lead>

    <div class="rg-page">
        <form method="POST" action="{{ route('imports.store') }}" enctype="multipart/form-data" class="rg-form">
            @csrf
            <x-ds.panel title="What is in the file?">
                <div class="rg-grid">
                    <x-ds.select label="The file contains" name="kind" :options="collect($kinds)->mapWithKeys(fn ($k) => [$k->value => $k->label()])->all()" :selected="old('kind', 'asset_register')" required />
                    <div class="ds-field rg-span">
                        <label class="ds-field__label" for="file">File<span class="ds-field__req"> (required)</span></label>
                        <input class="ds-input" id="file" name="file" type="file" required accept=".csv,.txt,.tsv,.xlsx" aria-describedby="file-hint @error('file') file-error @enderror">
                        <p class="ds-field__hint" id="file-hint">CSV or Excel (.xlsx), up to {{ $max }} MB and {{ number_format($rows) }} rows. Save an old .xls or a workbook with macros as .xlsx or CSV first.</p>
                        @error('file')<p class="ds-field__error" id="file-error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="rg-actions"><x-ds.button type="submit" icon="upload">Upload and map the columns</x-ds.button></div>
            </x-ds.panel>
        </form>

        <x-ds.panel title="What each kind of file does">
            <dl class="rg-kinds">
                @foreach ($kinds as $k)
                    <div>
                        <dt>{{ $k->label() }}</dt>
                        <dd>{{ $k->summary() }} <a href="{{ route('imports.template', $k->value) }}" download>Download a template</a></dd>
                    </div>
                @endforeach
            </dl>
            <p class="ds-muted">Dates are read day first, so 04/05/2025 is 4 May. Amounts are in rand. A blank cell never clears a value that is already in the register, and a column you do not map is never touched.</p>
        </x-ds.panel>
    </div>
</x-account-layout>
