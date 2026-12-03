@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Audit trail</x-slot:title>
    <x-slot:heading>Audit trail</x-slot:heading>
    <x-slot:lead>Who did what, when, from where, from what value to what value, and why. Entries cannot be changed or removed, and each one is chained to the one before it.</x-slot:lead>
    <x-slot:actions>@if ($canExport)<x-ds.button variant="quiet" icon="download" :href="route('audit.export', $filters)">Export CSV</x-ds.button>@endif</x-slot:actions>

    <div class="rg-page">
        @if ($verified)
            <x-ds.alert :tone="$verified['ok'] ? 'pos' : 'crit'" :title="$verified['ok'] ? 'The chain is intact' : 'The chain is broken'">{{ $verified['message'] }}</x-ds.alert>
        @endif

        @if ($canVerify)
            <form method="POST" action="{{ route('audit.verify') }}" class="rg-actions">
                @csrf
                <x-ds.button type="submit" variant="quiet" icon="shield-check">Verify the whole chain</x-ds.button>
                <span class="ds-muted">Recomputes every entry's fingerprint and checks each one follows the last.</span>
            </form>
        @endif

        <form method="GET" action="{{ route('audit.index') }}" class="rg-filters" aria-label="Filter the trail">
            <div class="rg-filters__grid">
                <x-ds.select label="Action" name="action" :options="['' => 'Any'] + $actions->mapWithKeys(fn ($a) => [$a => $a])->all()" :selected="$filters['action'] ?? ''" />
                <x-ds.input label="Subject type" name="subject_type" :value="$filters['subject_type'] ?? ''" hint="For example asset." />
                <x-ds.input label="Subject number" name="subject_id" inputmode="numeric" :value="$filters['subject_id'] ?? ''" />
                <x-ds.input label="Person number" name="actor" inputmode="numeric" :value="$filters['actor'] ?? ''" />
                <x-ds.input label="From" name="from" type="date" :value="$filters['from'] ?? ''" />
                <x-ds.input label="To" name="to" type="date" :value="$filters['to'] ?? ''" />
            </div>
            <div class="rg-filters__buttons">
                <x-ds.button type="submit" icon="filter">Apply filters</x-ds.button>
                @if ($filters !== [])<x-ds.button variant="quiet" :href="route('audit.index')">Clear</x-ds.button>@endif
            </div>
        </form>

        @if ($entries->isEmpty())
            <x-ds.empty-state title="{{ $filters === [] ? 'The trail is empty' : 'Nothing matches those filters' }}" icon="clock">
                {{ $filters === [] ? 'Entries appear as people sign in and change the register.' : 'Loosen a filter or clear them all.' }}
            </x-ds.empty-state>
        @else
            <x-ds.table caption="Audit entries, newest first">
                <x-slot:head><tr><th scope="col" class="is-num">No.</th><th scope="col">When</th><th scope="col">Who</th><th scope="col">What</th><th scope="col">Subject</th><th scope="col">Change</th></tr></x-slot:head>
                @foreach ($entries as $e)
                    <tr>
                        <td data-label="No." class="is-num rg-code">{{ $e->seq }}</td>
                        <td data-label="When"><time datetime="{{ \Carbon\CarbonImmutable::parse($e->created_at, 'UTC')->toIso8601String() }}">{{ \Carbon\CarbonImmutable::parse($e->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i:s') }}</time></td>
                        <td data-label="Who">{{ $e->actor?->name ?? 'System' }}</td>
                        <td data-label="What">{{ $e->action }}@if ($e->approval_status)<span class="rg-sub">{{ $e->approval_status }}</span>@endif</td>
                        <td data-label="Subject">@if ($e->subject_type){{ str_replace('_', ' ', $e->subject_type) }} {{ $e->subject_id }}@else None @endif</td>
                        <td data-label="Change">
                            @if ($e->reason || $e->before || $e->after)
                                <details class="rg-entry">
                                    <summary>Show the change</summary>
                                    <dl>
                                        @if ($e->reason)<dt>Why</dt><dd style="font-family: var(--font-text); font-size: var(--text-sm)">{{ $e->reason }}</dd>@endif
                                        @if ($e->before)<dt>Before</dt><dd>{{ $e->before }}</dd>@endif
                                        @if ($e->after)<dt>After</dt><dd>{{ $e->after }}</dd>@endif
                                        <dt>Source</dt><dd>{{ $e->source }}, request {{ $e->request_id }}</dd>
                                    </dl>
                                </details>
                            @else
                                <span class="ds-muted">No detail</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$entries" />
        @endif
    </div>
</x-account-layout>
