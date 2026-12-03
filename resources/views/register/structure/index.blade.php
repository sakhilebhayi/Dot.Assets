<x-account-layout>
    <x-slot:title>{{ $spec['label'] }}</x-slot:title>
    <x-slot:heading>{{ $spec['label'] }}</x-slot:heading>
    <x-slot:lead>The structure assets are filed under. Archiving hides an entry from new choices; the assets and history that use it keep it.</x-slot:lead>
    <x-slot:actions>@if ($canManage)<x-ds.button icon="plus" :href="route('structure.create', $kind)">Add {{ strtolower($spec['singular']) }}</x-ds.button>@endif</x-slot:actions>

    <div class="rg-page">
        <nav class="ds-subnav" aria-label="Structure">
            @foreach ($kinds as $key => $k)
                <a href="{{ route('structure.index', $key) }}" @if ($key === $kind) aria-current="page" @endif>{{ $k['label'] }}</a>
            @endforeach
        </nav>

        <nav class="ds-subnav" aria-label="Show">
            <a href="{{ route('structure.index', $kind) }}" @if (! $archived) aria-current="page" @endif>In use</a>
            <a href="{{ route('structure.index', ['kind' => $kind, 'archived' => 1]) }}" @if ($archived) aria-current="page" @endif>Archived</a>
        </nav>

        @if ($rows->isEmpty())
            <x-ds.empty-state :title="$archived ? 'Nothing is archived' : 'No '.strtolower($spec['label']).' yet'" :icon="$spec['icon']">
                {{ $archived ? 'Archived entries are listed here.' : 'Add the first one so assets can be filed under it.' }}
                @if ($canManage && ! $archived)
                        <x-slot:actions><x-ds.button icon="plus" :href="route('structure.create', $kind)">Add {{ strtolower($spec['singular']) }}</x-ds.button></x-slot:actions>
                    @endif
            </x-ds.empty-state>
        @else
            <x-ds.table :caption="$spec['label']">
                <x-slot:head>
                    <tr>@foreach ($spec['columns'] as $label)<th scope="col">{{ $label }}</th>@endforeach @if ($canManage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr>
                </x-slot:head>
                @foreach ($rows as $row)
                    <tr>
                        @foreach ($spec['columns'] as $path => $label)
                            <td data-label="{{ $label }}">{{ $path === 'path' ? $row->path() : (data_get($row, $path) ?? 'None') }}</td>
                        @endforeach
                        @if ($canManage)
                            <td data-label="Actions">
                                <div class="rg-actions">
                                    @unless ($archived)<x-ds.button size="sm" variant="quiet" icon="edit" :href="route('structure.edit', [$kind, $row->id])">Edit<span class="ds-visually-hidden"> {{ $row->name ?? $row->code }}</span></x-ds.button>@endunless
                                    <form method="POST" action="{{ route($archived ? 'structure.restore' : 'structure.archive', [$kind, $row->id]) }}">
                                        @csrf
                                        <x-ds.button type="submit" size="sm" variant="quiet" :icon="$archived ? 'undo' : 'ban'">{{ $archived ? 'Restore' : 'Archive' }}<span class="ds-visually-hidden"> {{ $row->name ?? $row->code }}</span></x-ds.button>
                                    </form>
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$rows" />
        @endif
    </div>
</x-account-layout>
