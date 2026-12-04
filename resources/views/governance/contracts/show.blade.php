@php($rand = fn (int $cents) => \App\Support\Cents::format($cents))
@php($pc = fn (int $bp) => rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.').'%')
<x-account-layout>
    <x-slot:title>{{ $contract->reference }}</x-slot:title>
    <x-slot:heading>{{ $contract->reference }} {{ $contract->title }}</x-slot:heading>
    <x-slot:lead>{{ $contract->vendor }}. {{ $contract->status->label() }}, from {{ $contract->starts_on->format('j M Y') }} to {{ $contract->ends_on->format('j M Y') }}.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('contracts.index')">All contracts</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <dl class="sp-readouts">
            <div><dt>Monthly fee</dt><dd>{{ $rand($contract->monthly_fee_cents) }}</dd></div>
            <div><dt>Renewal notice</dt><dd>{{ $contract->renewal_notice_days }} days</dd></div>
            <div><dt>Support service level</dt><dd>{{ $contract->policy?->name ?? 'None' }}</dd></div>
            <div><dt>Manager</dt><dd>{{ $contract->manager?->name }}</dd></div>
        </dl>
        @if ($contract->description)<p>{{ $contract->description }}</p>@endif

        <section class="rg-section" aria-labelledby="levels">
            <h2 id="levels">What it promises, and what is owed when it is missed</h2>
            @if ($manage)
                <form method="POST" action="{{ route('contracts.levels', $contract) }}" class="rg-form">
                    @csrf @method('PUT')
                    <x-ds.table caption="Service levels of {{ $contract->reference }}">
                        <x-slot:head><tr><th scope="col">Measure</th><th scope="col">Target (%)</th><th scope="col">Credit per point missed (%)</th><th scope="col">Credit never more than (%)</th></tr></x-slot:head>
                        @foreach ($metrics as $m)
                            @php($level = $levels->get($m->value))
                            <tr>
                                <th scope="row" data-label="Measure">{{ $m->label() }}</th>
                                <td data-label="Target (%)"><input class="ds-input" type="text" inputmode="decimal" aria-label="Target for {{ $m->label() }}" name="levels[{{ $m->value }}][target]" id="t-{{ $m->value }}" value="{{ $level ? $level->target_basis_points / 100 : '' }}"></td>
                                <td data-label="Credit per point missed (%)"><input class="ds-input" type="text" inputmode="decimal" aria-label="Credit rate for {{ $m->label() }}" name="levels[{{ $m->value }}][credit]" id="c-{{ $m->value }}" value="{{ $level ? $level->credit_basis_points / 100 : '' }}"></td>
                                <td data-label="Credit never more than (%)"><input class="ds-input" type="text" inputmode="decimal" aria-label="Credit cap for {{ $m->label() }}" name="levels[{{ $m->value }}][cap]" id="p-{{ $m->value }}" value="{{ $level ? $level->credit_cap_basis_points / 100 : '' }}"></td>
                            </tr>
                        @endforeach
                    </x-ds.table>
                    <p class="ds-muted">Credits are a share of one month's fee. Leave a measure empty if the contract does not promise it.</p>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the levels</x-ds.button></div>
                </form>
            @elseif ($levels->isEmpty())
                <p class="ds-muted">No service level is set on this contract.</p>
            @else
                <x-ds.table caption="Service levels of {{ $contract->reference }}">
                    <x-slot:head><tr><th scope="col">Measure</th><th scope="col" class="is-num">Target</th><th scope="col" class="is-num">Credit per point missed</th><th scope="col" class="is-num">Credit never more than</th></tr></x-slot:head>
                    @foreach ($metrics as $m)
                        @php($level = $levels->get($m->value))
                        @if ($level)
                            <tr><th scope="row" data-label="Measure">{{ $m->label() }}</th><td data-label="Target" class="is-num rg-code">{{ $pc($level->target_basis_points) }}</td><td data-label="Credit per point missed" class="is-num rg-code">{{ $pc($level->credit_basis_points) }}</td><td data-label="Credit never more than" class="is-num rg-code">{{ $pc($level->credit_cap_basis_points) }}</td></tr>
                        @endif
                    @endforeach
                </x-ds.table>
            @endif
        </section>

        @if ($manage)
            <x-ds.panel title="Contract details">
                <form method="POST" action="{{ route('contracts.update', $contract) }}" class="rg-form">
                    @csrf @method('PUT')
                    <div class="rg-grid">
                        <x-ds.input label="Supplier" name="vendor" :value="old('vendor', $contract->vendor)" required maxlength="160" />
                        <x-ds.input label="Title" name="title" :value="old('title', $contract->title)" required maxlength="200" />
                        <x-ds.input label="Starts on" name="starts_on" type="date" :value="old('starts_on', $contract->starts_on->toDateString())" required />
                        <x-ds.input label="Ends on" name="ends_on" type="date" :value="old('ends_on', $contract->ends_on->toDateString())" required />
                        <x-ds.input label="Monthly fee (rand)" name="monthly_fee" :value="old('monthly_fee', number_format($contract->monthly_fee_cents / 100, 2, '.', ''))" inputmode="decimal" maxlength="20" />
                        <x-ds.input label="Renewal notice (days)" name="renewal_notice_days" type="number" min="0" max="365" :value="old('renewal_notice_days', $contract->renewal_notice_days)" />
                        <x-ds.select label="Support service level it follows" name="sla_policy_id" :options="$policies->pluck('name', 'id')->all()" placeholder="None" id="edit-policy" :value="old('sla_policy_id', $contract->sla_policy_id)" />
                        <div class="rg-span"><x-ds.textarea label="What it covers" name="description" :value="old('description', $contract->description)" rows="3" maxlength="3000" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                </form>
            </x-ds.panel>

            @if ($contract->status->value === 'draft')
                <x-ds.panel title="Activate it">
                    <p>Once active it is measured in every quarterly review it overlaps, and its levels can still be changed until it ends.</p>
                    <form method="POST" action="{{ route('contracts.activate', $contract) }}" class="rg-form">@csrf<div class="rg-form__buttons"><x-ds.button type="submit" icon="check-circle">Activate it</x-ds.button></div></form>
                </x-ds.panel>
            @endif

            <x-ds.panel title="End the contract">
                <p>An ended contract cannot be changed. Say why, so the history explains it.</p>
                <form method="POST" action="{{ route('contracts.terminate', $contract) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why it is ending" name="reason" required maxlength="1000" id="terminate-reason" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="danger" icon="x-circle">End the contract</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="history">
            <h2 id="history">History</h2>
            @if ($history->isEmpty())<p class="ds-muted">Nothing has happened to this contract yet.</p>
            @else
                <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('contract.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>@endforeach</ol>
            @endif
        </section>
        <x-documents-panel :subject="$contract" />
    </div>
</x-account-layout>
