<x-account-layout>
    <x-slot:title>Asset register</x-slot:title>
    <x-slot:heading>Asset register</x-slot:heading>
    <x-slot:lead>Every asset the company holds, with where it is, who has it and what stage of its life it is in.</x-slot:lead>
    <x-slot:actions>
        @if ($canExport)<x-ds.button variant="quiet" icon="download" :href="route('assets.export', $filters)">Export CSV</x-ds.button>@endif
        @if ($canCreate)<x-ds.button icon="plus" :href="route('assets.create')">Register an asset</x-ds.button>@endif
    </x-slot:actions>

    @php
        $pick = fn (array $map) => ['' => 'Any'] + $map;
        $enum = fn (array $cases) => collect($cases)->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
        $link = fn (string $key) => route('assets.index', array_merge($filters, ['sort' => $key, 'dir' => $sort === $key && $direction === 'asc' ? 'desc' : 'asc']));
        $aria = fn (string $key) => $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none';
    @endphp

    <div class="rg-page">
        <form method="GET" action="{{ route('assets.index') }}" class="rg-filters" role="search" aria-label="Filter the register">
            <x-ds.input label="Search" name="q" type="search" :value="$filters['q'] ?? ''" hint="Asset number, barcode, RFID tag, serial number or description." />
            {{-- Round 4: eight selects used to fill the first screen and push the table below the fold. They are folded away until asked for, and open by themselves when one is in use. --}}
            @php($more = collect($filters)->except(['q', 'sort', 'dir'])->filter(fn ($v) => $v !== '' && $v !== null)->count())
            <details class="rg-filters__more" @if ($more > 0) open @endif>
            <summary>More filters @if ($more > 0)<span class="rg-filters__count">({{ $more }} in use)</span>@endif</summary>
            <div class="rg-filters__grid">
                <x-ds.select label="Lifecycle" name="lifecycle" :options="$pick($enum($options['lifecycles']))" :selected="$filters['lifecycle'] ?? ''" />
                <x-ds.select label="Status" name="status" :options="$pick($enum($options['statuses']))" :selected="$filters['status'] ?? ''" />
                <x-ds.select label="Condition" name="condition" :options="$pick($enum($options['conditions']))" :selected="$filters['condition'] ?? ''" />
                <x-ds.select label="Category" name="category_id" :options="$pick($options['categories'])" :selected="$filters['category_id'] ?? ''" />
                <x-ds.select label="Department" name="department_id" :options="$pick($options['departments'])" :selected="$filters['department_id'] ?? ''" />
                <x-ds.select label="Cost centre" name="cost_centre_id" :options="$pick($options['costCentres'])" :selected="$filters['cost_centre_id'] ?? ''" />
                <x-ds.select label="Location" name="location_id" :options="$pick($options['locations'])" :selected="$filters['location_id'] ?? ''" />
                <x-ds.select label="Custodian" name="custodian_id" :options="$pick($options['custodians'])" :selected="$filters['custodian_id'] ?? ''" />
            </div>
            <div class="rg-filters__row">
                <x-ds.checkbox name="pending" value="1" label="Only assets awaiting approval" :checked="($filters['pending'] ?? '') === '1'" />
                <x-ds.checkbox name="archived" value="1" label="Show archived assets" :checked="($filters['archived'] ?? '') === '1'" />
            </div>
            </details>
            <div class="rg-filters__row">
                <div class="rg-filters__buttons">
                    <x-ds.button type="submit" icon="filter">Apply filters</x-ds.button>
                    @if ($filters !== [])<x-ds.button variant="quiet" :href="route('assets.index')">Clear</x-ds.button>@endif
                </div>
            </div>
        </form>

        @if ($assets->isEmpty())
            @if ($filters !== [])
                <x-ds.empty-state title="No asset matches those filters" icon="search">Loosen a filter or clear them all to see the whole register.<x-slot:actions><x-ds.button variant="quiet" :href="route('assets.index')">Clear filters</x-ds.button></x-slot:actions></x-ds.empty-state>
            @else
                <x-ds.empty-state title="The register is empty" icon="box">
                    Nothing has been registered for this company yet.
                    @if ($canCreate) Register the first asset; a second person then approves it.@else Someone with the right to register assets will add them.@endif
                    @if ($canCreate)
                        <x-slot:actions><x-ds.button :href="route('assets.create')" icon="plus">Register an asset</x-ds.button></x-slot:actions>
                    @endif
                </x-ds.empty-state>
            @endif
        @else
            <p class="rg-summary" role="status">{{ number_format($assets->total()) }} {{ \Illuminate\Support\Str::plural('asset', $assets->total()) }}{{ $filters !== [] ? ' match' : '' }}. Showing {{ $assets->firstItem() }} to {{ $assets->lastItem() }}.</p>
            <x-ds.table caption="Assets">
                <x-slot:head>
                    <tr>
                        <th scope="col" aria-sort="{{ $aria('asset_number') }}"><a class="rg-sort" href="{{ $link('asset_number') }}">Asset number</a></th>
                        <th scope="col" aria-sort="{{ $aria('description') }}"><a class="rg-sort" href="{{ $link('description') }}">Description</a></th>
                        <th scope="col">Category</th>
                        <th scope="col">Department</th>
                        <th scope="col">Location</th>
                        <th scope="col">Custodian</th>
                        <th scope="col">Lifecycle</th>
                        <th scope="col" class="is-num" aria-sort="{{ $aria('value') }}"><a class="rg-sort" href="{{ $link('value') }}">Current value</a></th>
                    </tr>
                </x-slot:head>
                @foreach ($assets as $asset)
                    <tr>
                        <td data-label="Asset number"><a class="rg-code" href="{{ route('assets.show', $asset) }}">{{ $asset->asset_number }}</a></td>
                        <td data-label="Description">{{ $asset->description }}@if ($asset->serial_number)<span class="rg-sub">Serial {{ $asset->serial_number }}</span>@endif</td>
                        <td data-label="Category">{{ $asset->category?->name ?? 'None' }}</td>
                        <td data-label="Department">{{ $asset->department?->name ?? 'None' }}</td>
                        <td data-label="Location">{{ $asset->location?->name ?? 'None' }}</td>
                        <td data-label="Custodian">{{ $asset->custodian?->name ?? 'None' }}</td>
                        <td data-label="Lifecycle">@include('register.partials.lifecycle-badge', ['asset' => $asset])</td>
                        <td data-label="Current value" class="is-num">{{ \App\Support\Cents::format($asset->current_value_cents) }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$assets" />
        @endif
    </div>
</x-account-layout>
