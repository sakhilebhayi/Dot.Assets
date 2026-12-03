<x-account-layout>
    <x-slot:title>Match the columns</x-slot:title>
    <x-slot:heading>Match the columns</x-slot:heading>
    <x-slot:lead>{{ $batch->original_name }}: {{ $batch->kind->label() }}. Say which column of the file holds what. We suggested the ones that looked right.</x-slot:lead>

    <div class="rg-page">
        @include('register.imports.partials.steps', ['batch' => $batch])
        @error('mapping')<x-ds.alert tone="crit">@foreach (array_unique(array_merge((array) $message)) as $line){{ $line }} @endforeach</x-ds.alert>@enderror
        @if ($errors->has('mapping.*') || $errors->has('as_at'))<x-ds.alert tone="crit">{{ $errors->first('as_at') ?: 'Check the columns chosen below.' }}</x-ds.alert>@endif

        @if (count($sheets) > 1)
            <form method="POST" action="{{ route('imports.sheet', $batch) }}" class="rg-filters">
                @csrf
                <div class="rg-filters__row">
                    <x-ds.select label="Sheet of the workbook" name="sheet" :options="array_combine($sheets, $sheets)" :selected="$batch->sheet ?? $sheets[0]" />
                    <x-ds.button type="submit" variant="quiet">Use this sheet</x-ds.button>
                </div>
            </form>
        @endif

        @if ($templates->isNotEmpty())
            <form method="GET" action="{{ route('imports.mapping', $batch) }}" class="rg-filters">
                <div class="rg-filters__row">
                    <x-ds.select label="Start from a saved mapping" name="template" :options="$templates->mapWithKeys(fn ($t) => [$t->id => $t->name])->all()" :selected="request('template')" placeholder="Choose one" />
                    <x-ds.button type="submit" variant="quiet">Use it</x-ds.button>
                </div>
            </form>
        @endif

        <form method="POST" action="{{ route('imports.mapping.save', $batch) }}" class="rg-form">
            @csrf
            <x-ds.panel title="Columns">
                <div class="rg-grid">
                    @foreach ($fields as $field => $spec)
                        <x-ds.select :label="$spec['label'].($spec['required'] ? ' (required)' : '')" :name="'mapping['.$field.']'" :id="'map-'.$field"
                            :options="array_combine($headers, array_map(fn ($h) => $h === '' ? '(unnamed column)' : $h, $headers))" :selected="$current[$field] ?? ''" placeholder="Not in the file" :hint="$spec['hint']" />
                    @endforeach
                </div>
            </x-ds.panel>

            <x-ds.panel title="Options">
                <div class="rg-grid">
                    @if ($batch->kind->updatesExisting())
                        <x-ds.select label="When the key already exists" name="mode" :options="['create_or_update' => 'Update it', 'create_only' => 'Refuse: only create new rows']" :selected="old('mode', $batch->option('mode', 'create_or_update'))" hint="The key is the asset number, or the code (a custodian's employee number, e-mail or name)." />
                    @endif
                    @if ($batch->kind === \App\Enums\ImportKind::AssetRegister)
                        <x-ds.select label="Lifecycle of new assets with none in the file" name="lifecycle" :options="collect($lifecycles)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :selected="old('lifecycle', $batch->option('lifecycle', 'in_service'))" hint="Assets already in use are normally In service." />
                    @endif
                    @if ($batch->kind->needsAsAt())
                        <x-ds.input label="{{ $batch->kind->isLedger() ? 'Period ends on' : 'As at' }}" name="as_at" type="date" :value="old('as_at', $batch->option('as_at'))" max="{{ now()->format('Y-m-d') }}" required hint="{{ $batch->kind->isLedger() ? 'The last day of the period these figures cover.' : 'The date this financial register is as at.' }}" />
                    @endif
                    @if ($batch->kind->isLedger())
                        <x-ds.input label="Period starts on" name="period_start" type="date" :value="old('period_start', $batch->option('period_start'))" hint="Optional. The first day of the period; one year before it ends when left empty." />
                    @endif
                    <x-ds.input label="Save this mapping as" name="template_name" :value="old('template_name')" hint="Optional. Next time you can start from it." />
                </div>
            </x-ds.panel>

            @if ($preview !== [])
                <x-ds.panel title="First rows of the file">
                    <div class="im-scroll" tabindex="0" role="region" aria-label="The first {{ count($preview) }} rows as they are in the file">
                        <table class="im-plain">
                            <thead><tr>@foreach ($headers as $h)<th scope="col">{{ $h === '' ? '(unnamed)' : $h }}</th>@endforeach</tr></thead>
                            <tbody>@foreach ($preview as $row)<tr>@foreach ($headers as $i => $h)<td>{{ $row[$i] ?? '' }}</td>@endforeach</tr>@endforeach</tbody>
                        </table>
                    </div>
                </x-ds.panel>
            @endif

            <div class="rg-actions">
                <x-ds.button type="submit" name="check" value="1" icon="check">Save and check the file</x-ds.button>
                <x-ds.button type="submit" variant="quiet">Save the columns only</x-ds.button>
                <x-ds.button variant="quiet" :href="route('imports.show', $batch)">Back</x-ds.button>
            </div>
        </form>
    </div>
</x-account-layout>
