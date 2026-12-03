@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Reconciliation</x-slot:title>
    <x-slot:heading>Reconciliation</x-slot:heading>
    <x-slot:lead>Set the register against the financial register, the ledger and the verification results. Every difference becomes a case with an owner, a due date and a decision made by someone other than the person who proposed it.</x-slot:lead>
    <x-slot:actions>@if ($canConfigure)<x-ds.button variant="quiet" icon="sliders" :href="route('reconciliation.rules')">Matching rules</x-ds.button>@endif</x-slot:actions>

    <div class="rg-page">
        @if ($canStart)
            <x-ds.panel title="Start a run">
                @if ($options['financial'] === [])
                    <x-ds.empty-state title="There is no financial register to reconcile against" icon="upload">
                        Import the fixed-asset register of the finance system (Imports, then Financial register) and have a second person approve it. A run is made from approved imports only.
                        <x-ds.button class="rg-empty-action" icon="upload" :href="route('imports.create')">Import a file</x-ds.button>
                    </x-ds.empty-state>
                @else
                    @error('run')<x-ds.alert tone="crit" title="The run was not started">{{ $message }}</x-ds.alert>@enderror
                    <form method="POST" action="{{ route('reconciliation.runs.store') }}" class="rg-form">
                        @csrf
                        <div class="rg-grid">
                            <x-ds.select label="Financial register" name="financial_batch_id" :options="$options['financial']" :selected="old('financial_batch_id')" hint="The newest one when you leave it as it is." />
                            <x-ds.select label="General ledger" name="ledger_batch_id" :options="$options['ledger']" placeholder="Not used" :selected="old('ledger_batch_id')" hint="Adds the roll-forward and the additions totals." />
                            <x-ds.select label="Annual financial statement" name="statement_batch_id" :options="$options['statement']" placeholder="Not used" :selected="old('statement_batch_id')" hint="Last year's closing carried into this year's opening." />
                            <x-ds.select label="Verification project" name="verification_project_id" :options="$options['projects']" placeholder="Not used" :selected="old('verification_project_id')" hint="Adds what was not verified, not found or not registered." />
                            <x-ds.select label="Department" name="department_id" :options="$options['departments']" placeholder="Whole organisation" :selected="old('department_id')" />
                            <x-ds.select label="Cost centre" name="cost_centre_id" :options="$options['costCentres']" placeholder="All cost centres" :selected="old('cost_centre_id')" />
                            <x-ds.input label="Period starts on" name="period_start" type="date" :value="old('period_start')" hint="For the additions. A year before the end when empty." />
                            <x-ds.input label="Period ends on" name="period_end" type="date" :value="old('period_end')" hint="The date of the financial register when empty." />
                        </div>
                        <div class="rg-form__buttons">
                            <x-ds.button type="submit" icon="check">Start the run</x-ds.button>
                            <x-ds.checkbox name="again" value="1" label="Run again, even if nothing has changed" id="again" :checked="(bool) old('again')" />
                        </div>
                    </form>
                @endif
            </x-ds.panel>
        @endif

        @if ($runs->isEmpty())
            <x-ds.empty-state title="No runs yet" icon="receipt">A run lists every way the register and finance disagree. Nothing is counted until one has been made.</x-ds.empty-state>
        @else
            <x-ds.table caption="Reconciliation runs, newest first">
                <x-slot:head><tr><th scope="col">Run</th><th scope="col">Period ends</th><th scope="col">State</th><th scope="col" class="is-num">Cases still open</th><th scope="col">Started by</th><th scope="col">Started</th></tr></x-slot:head>
                @foreach ($runs as $run)
                    <tr>
                        <td data-label="Run"><a href="{{ route('reconciliation.runs.show', $run) }}">Run {{ $run->id }}</a><span class="rg-sub">Version {{ $run->version }}</span></td>
                        <td data-label="Period ends" class="rg-code">{{ $run->period_end->format('j M Y') }}</td>
                        <td data-label="State"><x-ds.badge :tone="['queued' => 'neutral', 'running' => 'info', 'completed' => 'cau', 'failed' => 'crit', 'approved' => 'pos'][$run->status->value]">{{ $run->status->label() }}</x-ds.badge></td>
                        <td data-label="Cases still open" class="is-num rg-code">{{ $open[$run->id] === null ? '-' : number_format($open[$run->id]) }}</td>
                        <td data-label="Started by">{{ $run->starter?->name }}</td>
                        <td data-label="Started" class="rg-code">{{ $run->created_at->setTimezone($tz)->format('j M Y, H:i') }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$runs" />
        @endif
    </div>
</x-account-layout>
