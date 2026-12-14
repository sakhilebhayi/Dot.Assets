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

        @if ($packs !== [])
            <x-ds.section id="starter-packs" title="Start from a starter pack" lead="Ready-made categories for common kinds of business, with the routine maintenance that goes with them. A pack only adds what you do not have yet, and you can edit or archive anything it adds. Useful lives are typical working lives for planning, not tax write-off periods: your accountant sets the lives you report.">
                <ul class="rg-packs" role="list">
                    @foreach ($packs as $key => $pack)
                        @php($left = $pack['missing']['categories'] + ($pack['withPlans'] ? $pack['missing']['plans'] : 0))
                        <li class="rg-pack">
                            <div class="rg-pack__about">
                                <h3 class="rg-pack__name">{{ $pack['name'] }}</h3>
                                <p class="rg-pack__for">{{ $pack['for'] }}</p>
                            </div>
                            <div class="rg-pack__contents">
                                <p class="rg-pack__label">{{ count($pack['categories']) }} categories</p>
                                <ul class="rg-pack__codes" role="list">
                                    @foreach ($pack['categories'] as $category)
                                        <li><code>{{ $category['code'] }}</code> {{ $category['name'] }}</li>
                                    @endforeach
                                </ul>
                                <p class="rg-pack__label">{{ count($pack['plans']) }} maintenance plans</p>
                                <ul class="rg-pack__plans" role="list">
                                    @foreach ($pack['plans'] as $plan)
                                        <li>{{ $plan['name'] }} <span class="rg-pack__every">every {{ $plan['interval_days'] }} days</span></li>
                                    @endforeach
                                </ul>
                            </div>
                            <div class="rg-pack__act">
                                @if ($left === 0)
                                    <p class="rg-pack__done"><x-ds.icon name="check" /> Already added</p>
                                @else
                                    <form method="POST" action="{{ route('structure.starter-pack', $key) }}" class="rg-pack__form">
                                        @csrf
                                        @if ($pack['withPlans'] && $pack['missing']['plans'] > 0)
                                            <x-ds.checkbox name="with_plans" :id="'with-plans-'.$key" :checked="true" label="Add the maintenance plans too" hint="Active from today; each is first due one full interval from now." />
                                        @endif
                                        <x-ds.button type="submit" icon="plus">Add {{ $pack['missing']['categories'] > 0 ? $pack['missing']['categories'].' '.($pack['missing']['categories'] === 1 ? 'category' : 'categories') : 'the plans' }}<span class="ds-visually-hidden"> from the {{ $pack['name'] }} pack</span></x-ds.button>
                                    </form>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </x-ds.section>
        @endif
    </div>
</x-account-layout>
