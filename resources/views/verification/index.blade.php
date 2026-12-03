@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Verification</x-slot:title>
    <x-slot:heading>Verification</x-slot:heading>
    <x-slot:lead>Check that every asset in the register is where it should be. A project says what to check, when, and who does it; the results are decided by someone who took no part.</x-slot:lead>
    <x-slot:actions>@if ($canCreate)<x-ds.button icon="plus" :href="route('verification.create')">New project</x-ds.button>@endif</x-slot:actions>

    <div class="rg-page">
        <nav class="rg-tabs" aria-label="Show projects">
            <a href="{{ route('verification.index') }}" @if ($status === null) aria-current="page" @endif>All</a>
            @foreach ($statuses as $s)
                <a href="{{ route('verification.index', ['status' => $s->value]) }}" @if ($status === $s) aria-current="page" @endif>{{ $s->label() }}</a>
            @endforeach
        </nav>

        @if ($projects->isEmpty())
            <x-ds.empty-state title="{{ $seesAll ? 'No verification projects yet' : 'No project is waiting for you' }}" icon="scan">
                @if ($seesAll)
                    A project names what to check (a department, a cost centre or a place), the dates, and the people who will scan. Nothing is counted until one is running.
                    @if ($canCreate)<x-ds.button class="rg-empty-action" icon="plus" :href="route('verification.create')">New project</x-ds.button>@endif
                @else
                    You will see a project here when a supervisor names you as one of its verifiers and starts it.
                @endif
            </x-ds.empty-state>
        @else
            <x-ds.table caption="Verification projects">
                <x-slot:head><tr><th scope="col">Project</th><th scope="col">State</th><th scope="col">Period</th><th scope="col" class="is-num">Verifiers</th><th scope="col" class="is-num">Scans</th><th scope="col"><span class="ds-visually-hidden">Open</span></th></tr></x-slot:head>
                @foreach ($projects as $p)
                    <tr>
                        <td data-label="Project"><a href="{{ route('verification.show', $p) }}">{{ $p->name }}</a></td>
                        <td data-label="State"><x-ds.badge :tone="['draft' => 'neutral', 'active' => 'pos', 'closed' => 'ink'][$p->status->value]">{{ $p->status->label() }}</x-ds.badge>@if ($p->isReviewed())<span class="rg-sub">Results approved</span>@endif</td>
                        <td data-label="Period" class="rg-code">{{ $p->period_start->format('j M Y') }} to {{ $p->period_end->format('j M Y') }}</td>
                        <td data-label="Verifiers" class="is-num rg-code">{{ $p->verifiers_count }}</td>
                        <td data-label="Scans" class="is-num rg-code">{{ number_format($p->scans_count) }}</td>
                        <td data-label="Open">
                            @can('perform', $p)<x-ds.button size="sm" icon="scan" :href="route('verification.station', $p)">Scan</x-ds.button>@endcan
                        </td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$projects" />
        @endif
    </div>
</x-account-layout>
