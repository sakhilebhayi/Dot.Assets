@php($rand = fn (int $cents) => 'R '.number_format($cents / 100, 2, '.', ' '))
@php($tone = fn ($s) => match ($s->value) { 'active' => 'pos', 'terminated' => 'crit', 'expired' => 'warn', default => 'neutral' })
<x-account-layout>
    <x-slot:title>Service contracts</x-slot:title>
    <x-slot:heading>Service contracts</x-slot:heading>
    <x-slot:lead>What each supplier has promised, for how long, and what they owe when a promise is missed. The quarterly review measures each one against the real support records.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        @if ($renewals->isNotEmpty())
            <section class="rg-section" aria-labelledby="renewals">
                <h2 id="renewals">Coming up for renewal</h2>
                <ul class="rg-history">
                    @foreach ($renewals as $row)
                        <li><a href="{{ route('contracts.show', $row['contract']) }}">{{ $row['contract']->reference }} {{ $row['contract']->title }}</a>
                            <span class="rg-sub">{{ $row['contract']->vendor }}, ends {{ $row['contract']->ends_on->format('j M Y') }} ({{ $row['days_left'] }} {{ \Illuminate\Support\Str::plural('day', $row['days_left']) }} left, notice period {{ $row['contract']->renewal_notice_days }})</span></li>
                    @endforeach
                </ul>
            </section>
        @endif

        <nav class="rg-tabs" aria-label="Which contracts">
            @foreach (['active' => 'Active', 'draft' => 'Drafts', 'ended' => 'Ended', 'all' => 'All'] as $key => $label)<a href="{{ route('contracts.index', ['show' => $key]) }}" @if ($show === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>

        @if ($contracts->isEmpty())
            <x-ds.empty-state title="No contract here" icon="file-text">Record a supplier's contract to hold it to the service levels it promised.</x-ds.empty-state>
        @else
            <x-ds.table caption="Service contracts">
                <x-slot:head><tr><th scope="col">Contract</th><th scope="col">Supplier</th><th scope="col">State</th><th scope="col">Runs</th><th scope="col" class="is-num">Monthly fee</th><th scope="col">Manager</th></tr></x-slot:head>
                @foreach ($contracts as $c)
                    <tr>
                        <td data-label="Contract"><a href="{{ route('contracts.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                        <td data-label="Supplier">{{ $c->vendor }}</td>
                        <td data-label="State"><x-ds.badge :tone="$tone($c->status)">{{ $c->status->label() }}</x-ds.badge></td>
                        <td data-label="Runs" class="rg-code">{{ $c->starts_on->format('j M Y') }} to {{ $c->ends_on->format('j M Y') }}</td>
                        <td data-label="Monthly fee" class="is-num rg-code">{{ $rand($c->monthly_fee_cents) }}</td>
                        <td data-label="Manager">{{ $c->manager?->name }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$contracts" />
        @endif

        @if ($canManage)
            <x-ds.panel title="Record a contract">
                <form method="POST" action="{{ route('contracts.store') }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.input label="Supplier" name="vendor" :value="old('vendor')" required maxlength="160" />
                        <x-ds.input label="Title" name="title" :value="old('title')" required maxlength="200" />
                        <x-ds.input label="Starts on" name="starts_on" type="date" :value="old('starts_on')" required />
                        <x-ds.input label="Ends on" name="ends_on" type="date" :value="old('ends_on')" required />
                        <x-ds.input label="Monthly fee (rand)" name="monthly_fee" :value="old('monthly_fee')" inputmode="decimal" maxlength="20" />
                        <x-ds.input label="Renewal notice (days)" name="renewal_notice_days" type="number" min="0" max="365" :value="old('renewal_notice_days', 90)" hint="How long before it ends you want to be reminded." />
                        <x-ds.select label="Support service level it follows" name="sla_policy_id" :options="$policies->pluck('name', 'id')->all()" placeholder="None" id="contract-policy" :value="old('sla_policy_id')" />
                        <div class="rg-span"><x-ds.textarea label="What it covers" name="description" :value="old('description')" rows="3" maxlength="3000" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Record it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
