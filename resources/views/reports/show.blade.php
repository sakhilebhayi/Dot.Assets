@php
    $key = $definition->key();
    $own = fn (array $change) => route('reports.show', ['report' => $key] + $change + $query);
    $filterKinds = $definition->filters();
    $sortUrl = fn (string $column) => $own(['sort' => $column, 'direction' => ($spec->sort === $column && $spec->direction === 'asc') ? 'desc' : 'asc', 'page' => null]);
    $groupable = collect($definition->columns())->filter(fn ($c) => $c->groupable);
    $sortable = collect($definition->columns())->filter(fn ($c) => $c->sortable);
@endphp
<x-account-layout>
    <x-slot:title>{{ $definition->label() }}</x-slot:title>
    <x-slot:heading>{{ $definition->label() }}</x-slot:heading>
    <x-slot:lead>{{ $definition->description() }}</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="list" :href="route('reports.index')">All reports</x-ds.button>
        <x-ds.button variant="quiet" icon="eye" :href="route('reports.print', ['report' => $key] + $query)">Print view</x-ds.button>
        @if ($canExport)
            <x-ds.button variant="quiet" icon="download" :href="route('reports.export', ['report' => $key, 'format' => 'csv'] + $query)">CSV</x-ds.button>
            <x-ds.button variant="quiet" icon="download" :href="route('reports.export', ['report' => $key, 'format' => 'xlsx'] + $query)">Excel</x-ds.button>
        @endif
    </x-slot:actions>

    <div class="rg-page rp-page">
        @if ($error)
            <x-ds.alert tone="cau" title="That choice could not be used">{{ $error }} The report below is the default one.</x-ds.alert>
        @endif

        <form method="GET" action="{{ route('reports.show', $key) }}" class="rp-builder" aria-label="Choose what this report shows">
            <details class="rp-block" @if ($spec->filters !== []) open @endif>
                <summary>Filters {{ $spec->filters !== [] ? '('.count($spec->filters).')' : '' }}</summary>
                <div class="rg-filters__grid">
                    @foreach ($filterKinds as $fkey => $filter)
                        @php($current = $spec->filters[$fkey] ?? '')
                        @if ($filter->kind === 'text')
                            <x-ds.input :label="$filter->label" :name="'filters['.$fkey.']'" :id="'f-'.$fkey" type="search" :value="$current" />
                        @elseif ($filter->kind === 'enum')
                            <x-ds.select :label="$filter->label" :name="'filters['.$fkey.']'" :id="'f-'.$fkey" :options="['' => 'Any'] + $filter->options" :selected="$current" />
                        @elseif ($filter->kind === 'from' || $filter->kind === 'to')
                            <x-ds.input :label="$filter->label" :name="'filters['.$fkey.']'" :id="'f-'.$fkey" type="date" :value="$current" />
                        @else
                            <x-ds.checkbox :name="'filters['.$fkey.']'" value="1" :id="'f-'.$fkey" :label="$filter->label" :checked="$current === '1'" />
                        @endif
                    @endforeach
                </div>
            </details>

            <details class="rp-block">
                <summary>Columns ({{ count($spec->columns) }} of {{ count($definition->columns()) }})</summary>
                <div class="rp-columns">
                    @foreach ($definition->columns() as $ckey => $column)
                        <x-ds.checkbox name="columns[]" :value="$ckey" :id="'c-'.$ckey" :label="$column->label" :checked="in_array($ckey, $spec->columns, true)" />
                    @endforeach
                </div>
            </details>

            <details class="rp-block" @if ($spec->group !== null) open @endif>
                <summary>Order and grouping</summary>
                <div class="rg-filters__grid">
                    <x-ds.select label="Sort by" name="sort" id="r-sort" :options="$sortable->map(fn ($c) => $c->label)->all()" :selected="$spec->sort" />
                    <x-ds.select label="Direction" name="direction" id="r-direction" :options="['asc' => 'Smallest or oldest first', 'desc' => 'Largest or newest first']" :selected="$spec->direction" />
                    <x-ds.select label="Group by" name="group" id="r-group" :options="['' => 'No grouping: list the rows'] + $groupable->map(fn ($c) => $c->label)->all()" :selected="$spec->group ?? ''" hint="Counts the rows in each group and adds up the columns that add up." />
                </div>
            </details>

            <div class="rg-filters__buttons rp-run">
                <x-ds.button type="submit" icon="filter">Run report</x-ds.button>
                @if ($query !== [])<x-ds.button variant="quiet" :href="route('reports.show', $key)">Clear</x-ds.button>@endif
            </div>
        </form>

        @if ($grouped !== null)
            <section class="rg-section" aria-labelledby="rp-groups">
                <h2 id="rp-groups">By {{ strtolower($grouped['label']) }}</h2>
                @if ($grouped['rows'] === [])
                    <x-ds.empty-state title="Nothing matches" icon="search">No rows are left after the filters. Change or clear them to see more.</x-ds.empty-state>
                @else
                    <x-chart.bars :title="'Rows by '.strtolower($grouped['label'])" :rows="collect($grouped['rows'])->map(fn ($r) => ['label' => $r['label'], 'value' => $r['count'], 'shown' => number_format($r['count'], 0, '.', ' ')])->all()" unit="Rows" :group="$grouped['label']" level="3" :table="false" />
                    <x-ds.table :caption="'Rows by '.strtolower($grouped['label'])">
                        <x-slot:head><tr><th scope="col">{{ $grouped['label'] }}</th><th scope="col" class="is-num">Rows</th>@foreach ($grouped['headers'] as $h)<th scope="col" class="is-num">{{ $h }}</th>@endforeach</tr></x-slot:head>
                        @foreach ($grouped['rows'] as $row)
                            <tr>
                                <td data-label="{{ $grouped['label'] }}">{{ $row['label'] }}</td>
                                <td data-label="Rows" class="is-num rg-code">{{ number_format($row['count'], 0, '.', ' ') }}</td>
                                @foreach ($row['sums'] as $i => $sum)<td data-label="{{ $grouped['headers'][$i] ?? '' }}" class="is-num rg-code">{{ $sum }}</td>@endforeach
                            </tr>
                        @endforeach
                    </x-ds.table>
                    @if ($grouped['truncated'])<p class="rg-summary">Only the {{ \App\Services\Reports\ReportRunner::MAX_GROUPS }} largest groups are listed. Add a filter to narrow it.</p>@endif
                @endif
            </section>
        @else
            <section class="rg-section" aria-labelledby="rp-rows">
                <h2 id="rp-rows">{{ number_format($totals['count'], 0, '.', ' ') }} {{ $totals['count'] === 1 ? 'row' : 'rows' }}</h2>
                @if ($totals['sums'] !== [])
                    <dl class="sp-readouts">
                        @foreach ($totals['sums'] as $ckey => $sum)
                            <div><dt>Total {{ strtolower($definition->column($ckey)?->label ?? '') }}</dt><dd>{{ $sum }}</dd></div>
                        @endforeach
                    </dl>
                @endif

                @if ($page['rows'] === [])
                    <x-ds.empty-state title="Nothing matches" icon="search">No rows are left after the filters, or this report has no data yet. Change or clear the filters to see more.</x-ds.empty-state>
                @else
                    <x-ds.table :caption="$definition->label()">
                        <x-slot:head>
                            <tr>
                                @foreach ($spec->columns as $ckey)
                                    @php($column = $definition->column($ckey))
                                    <th scope="col" @class(['is-num' => $column?->isNumeric()]) @if ($spec->sort === $ckey) aria-sort="{{ $spec->direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                                        @if ($column?->sortable)<a class="rg-sort" href="{{ $sortUrl($ckey) }}">{{ $column->label }}</a>@else {{ $column?->label }} @endif
                                    </th>
                                @endforeach
                            </tr>
                        </x-slot:head>
                        @foreach ($page['rows'] as $cells)
                            <tr>
                                @foreach ($cells as $i => $cell)
                                    @php($column = $definition->column($spec->columns[$i]))
                                    <td data-label="{{ $headers[$i] ?? '' }}" @class(['is-num rg-code' => $column?->isNumeric()])>{{ $cell }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </x-ds.table>

                    @if ($page['pages'] > 1)
                        <nav class="rp-pager" aria-label="Pages of this report">
                            @if ($page['page'] > 1)<a class="ds-btn ds-btn--quiet ds-btn--md" href="{{ $own(['page' => $page['page'] - 1]) }}">Previous</a>@endif
                            <span>Page {{ $page['page'] }} of {{ $page['pages'] }}</span>
                            @if ($page['page'] < $page['pages'])<a class="ds-btn ds-btn--quiet ds-btn--md" href="{{ $own(['page' => $page['page'] + 1]) }}">Next</a>@endif
                        </nav>
                    @endif
                    @if ($totals['count'] > $limit)<p class="rg-summary">An export holds the first {{ number_format($limit, 0, '.', ' ') }} rows. Add a filter to export the rest in parts.</p>@endif
                @endif
            </section>
        @endif

        @if ($canBuild)
            <section class="rg-section" aria-labelledby="rp-save">
                <h2 id="rp-save">Keep this report</h2>
                <form method="POST" action="{{ route('reports.save', $key) }}" class="rp-save">@csrf
                    @foreach ($spec->columns as $ckey)<input type="hidden" name="columns[]" value="{{ $ckey }}">@endforeach
                    @foreach ($spec->filters as $fkey => $fvalue)<input type="hidden" name="filters[{{ $fkey }}]" value="{{ $fvalue }}">@endforeach
                    <input type="hidden" name="sort" value="{{ $spec->sort }}">
                    <input type="hidden" name="direction" value="{{ $spec->direction }}">
                    <input type="hidden" name="group" value="{{ $spec->group }}">
                    <x-ds.input label="Name" name="name" id="rp-name" required hint="You can open it again from the reports page." />
                    <x-ds.checkbox name="shared" value="1" id="rp-shared" label="Share with everyone in the organisation who may run this report" />
                    <x-ds.button type="submit" icon="bookmark">Save report</x-ds.button>
                </form>
            </section>
        @endif
    </div>
</x-account-layout>
