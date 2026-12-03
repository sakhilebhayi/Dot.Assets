@php($editing = $row->exists)
<x-account-layout>
    <x-slot:title>{{ $editing ? 'Edit' : 'Add' }} {{ strtolower($spec['singular']) }}</x-slot:title>
    <x-slot:heading>{{ $editing ? 'Edit' : 'Add' }} {{ strtolower($spec['singular']) }}</x-slot:heading>

    <div class="rg-page">
        <form method="POST" action="{{ $editing ? route('structure.update', [$kind, $row->id]) : route('structure.store', $kind) }}" class="rg-form">
            @csrf
            @if ($editing) @method('PUT') @endif
            <x-ds.panel>
                <div class="rg-grid">
                    @foreach ($spec['fields'] as $field => $f)
                        @if ($f['type'] === 'select')
                            <x-ds.select :label="$f['label']" :name="$field" :options="['' => 'None'] + ($options[$f['options']] ?? [])" :selected="old($field, $row->{$field} ?? '')" :hint="$f['hint'] ?? null" />
                        @else
                            <x-ds.input :label="$f['label']" :name="$field" :type="$f['type']" :value="old($field, $row->{$field})" :required="$f['required'] ?? false" :hint="$f['hint'] ?? null" />
                        @endif
                    @endforeach
                </div>
            </x-ds.panel>
            <div class="rg-actions">
                <x-ds.button type="submit" icon="check">Save</x-ds.button>
                <x-ds.button variant="quiet" :href="route('structure.index', $kind)">Cancel</x-ds.button>
            </div>
        </form>
    </div>
</x-account-layout>
