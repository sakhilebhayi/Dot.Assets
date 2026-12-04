@php
    $tz = config('app.timezone');
    $m = fn ($c) => $c === null ? '' : \App\Support\Cents::format((int) $c);
    $d = $exception->detail ?? [];
    $class = $exception->class;
    $sentence = match ($class) {
        \App\Enums\ReconClass::MissingInFinance, \App\Enums\ReconClass::AdditionNotInFinance => 'The asset is in the register but no line of the financial register belongs to it.',
        \App\Enums\ReconClass::MissingInRegister => 'The financial register has this line but no asset in the register belongs to it.',
        \App\Enums\ReconClass::CostDifference => 'The register says the asset cost '.$m($exception->register_cents).' and finance says '.$m($exception->finance_cents).'.',
        \App\Enums\ReconClass::ValueDifference => 'The register says it is worth '.$m($exception->register_cents).' and finance says '.$m($exception->finance_cents).'.',
        \App\Enums\ReconClass::CostCentreDifference => 'The register has it under '.($d['register'] ?? 'no cost centre').' and finance under '.($d['finance'] ?? 'none').'.',
        \App\Enums\ReconClass::DescriptionDifference => 'The register calls it "'.($d['register'] ?? '').'" and finance calls it "'.($d['finance'] ?? '').'".',
        \App\Enums\ReconClass::DateDifference => 'Acquired on '.($d['register'] ?? '?').' in the register and '.($d['finance'] ?? '?').' in finance, '.($d['days'] ?? '?').' days apart.',
        \App\Enums\ReconClass::DuplicateNumber => $d['note'] ?? 'The number is used more than once.',
        \App\Enums\ReconClass::DuplicateSerial => $d['note'] ?? 'More than one asset has this serial number.',
        \App\Enums\ReconClass::DisposedButPresent => 'Finance has disposed of it, but the register still has it as '.($d['lifecycle'] ?? 'in use').'.',
        \App\Enums\ReconClass::RetiredButFinanciallyActive => 'The register has it as '.($d['lifecycle'] ?? 'retired').', but finance still carries it.',
        \App\Enums\ReconClass::MissingButFinanciallyActive => 'It could not be found ('.($d['source'] ?? 'in the register').'), but finance still carries it.',
        \App\Enums\ReconClass::NotVerified => 'Finance carries it, and it was in scope for '.($d['project'] ?? 'the verification project').', but nobody verified it.',
        \App\Enums\ReconClass::Unregistered => 'The code was scanned in '.($d['project'] ?? 'a verification project').' and is not in the register.',
        \App\Enums\ReconClass::PossibleMatch => 'Finance line '.$exception->asset_number.' may be register asset '.($d['register_number'] ?? '?').' (confidence '.$exception->confidence.' of 100, '.($d['level'] ?? 'possible').')'.(! empty($d['close_call_with']) ? '. Another asset, '.$d['close_call_with'].', scored almost as well.' : '.'),
        \App\Enums\ReconClass::Invalid => implode(' ', $d['reasons'] ?? ['The line does not read sensibly.']),
        \App\Enums\ReconClass::AdditionDuplicate => 'This new acquisition looks like '.($d['first'] ?? 'another one').' (same '.($d['by'] ?? 'details').').',
        \App\Enums\ReconClass::AdditionsTotalDifference => 'The ledger says '.$m($d['ledger_additions'] ?? 0).' was added; the register says '.$m($d['register_additions'] ?? 0).'.',
        \App\Enums\ReconClass::RollForwardVariance => 'Opening plus additions less disposals and depreciation is '.$m($d['expected_closing'] ?? 0).', but the ledger closes at '.$m($d['closing'] ?? 0).'.',
        \App\Enums\ReconClass::LedgerDifference => 'The ledger closes at '.$m($d['ledger_closing'] ?? 0).'; the financial register holds '.$m($d['financial_register'] ?? 0).' for the account'.(isset($d['asset_register']) ? ' and the asset register '.$m($d['asset_register']) : '').'.',
        \App\Enums\ReconClass::ContinuityBreak => 'The statement closed at '.$m($d['statement_closing'] ?? 0).' but the ledger opens at '.$m($d['ledger_opening'] ?? 0).'.',
    };
    $tone = ['crit' => 'crit', 'warn' => 'cau', 'info' => 'neutral'][$class->severity()];
@endphp
<x-account-layout>
    <x-slot:title>{{ $exception->reference() }}</x-slot:title>
    <x-slot:heading>{{ $exception->reference() }}</x-slot:heading>
    <x-slot:lead>{{ $class->label() }}: {{ $exception->asset_number }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('reconciliation.runs.show', $exception->run)">{{ $exception->run->label() }}</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('case')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @if ($exception->run->isSignedOff())<x-ds.alert tone="pos" title="Signed off">This run was signed off, so the case can no longer change.</x-ds.alert>@endif
        @if ($exception->status === \App\Enums\ExceptionStatus::Superseded)<x-ds.alert tone="info" title="Replaced">A newer run of the same period replaced this case.</x-ds.alert>@endif

        <dl class="rg-facts">
            <div><dt>State</dt><dd>{{ $exception->status->label() }}</dd></div>
            <div><dt>Kind</dt><dd><x-ds.badge :tone="$tone">{{ $class->label() }}</x-ds.badge></dd></div>
            <div><dt>Asset</dt><dd>@if ($exception->asset)<a href="{{ route('assets.show', $exception->asset) }}">{{ $exception->asset->asset_number }}</a> {{ $exception->asset->description }}@else Not in the register @endif</dd></div>
            <div><dt>Raised</dt><dd class="is-num">{{ $exception->created_at->setTimezone($tz)->format('j M Y') }} ({{ $exception->ageDays() }} days ago)</dd></div>
            <div><dt>Owner</dt><dd>{{ $exception->owner?->name ?? 'Nobody' }}</dd></div>
            <div><dt>Due</dt><dd class="is-num">@if ($exception->due_on){{ $exception->due_on->format('j M Y') }}@if ($exception->isOverdue()) (past due)@endif @else Not set @endif</dd></div>
            <div><dt>First step</dt><dd>{{ $class->action() }}</dd></div>
            @if ($exception->match_layer)<div><dt>Found by</dt><dd>{{ str_replace('_', ' ', $exception->match_layer) }}@if ($exception->confidence !== null && $exception->confidence < 100), confidence {{ $exception->confidence }}@endif</dd></div>@endif
        </dl>

        <section class="rg-section" aria-labelledby="what">
            <h2 id="what">What differs</h2>
            <p>{{ $sentence }}</p>
            @if ($exception->register_cents !== null || $exception->finance_cents !== null)
                <dl class="rg-facts">
                    <div><dt>Register</dt><dd class="is-num">{{ $m($exception->register_cents) ?: 'None' }}</dd></div>
                    <div><dt>Finance</dt><dd class="is-num">{{ $m($exception->finance_cents) ?: 'None' }}</dd></div>
                    @if ($exception->difference_cents !== null)<div><dt>Difference</dt><dd class="is-num">{{ $m($exception->difference_cents) }}</dd></div>@endif
                </dl>
            @endif
        </section>

        @if ($exception->status === \App\Enums\ExceptionStatus::Proposed)
            <x-ds.panel title="Waiting for a decision">
                <p><strong>{{ $exception->resolution?->label() }}</strong>, proposed by {{ $exception->proposer?->name }} on {{ $exception->proposed_at?->setTimezone($tz)->format('j M Y, H:i') }}.</p>
                <p>{{ $exception->proposal_reason }}</p>
                @if (! empty($exception->proposal['fields']))
                    <p class="rg-sub">It would change the register: @foreach ($exception->proposal['fields'] as $field => $value){{ str_replace('_', ' ', $field) }} to {{ $value }}@if (! $loop->last), @endif @endforeach.</p>
                @endif
                @if (! empty($exception->proposal['path']))<p class="rg-sub">It would move the asset from {{ $exception->proposal['from'] }} through {{ implode(', then ', $exception->proposal['path']) }}.</p>@endif
                @if ($isProposer)<p class="ds-muted">You proposed this, so someone else has to decide it.</p>@endif
                @if ($canDecide)
                    <form method="POST" action="{{ route('reconciliation.cases.decide', $exception) }}" class="rg-form">
                        @csrf
                        <x-ds.input label="Note" name="note" maxlength="500" hint="Needed to turn it down." />
                        <div class="rg-form__buttons">
                            <x-ds.button type="submit" name="decision" value="approve" icon="check">Approve and carry it out</x-ds.button>
                            <x-ds.button type="submit" name="decision" value="reject" variant="quiet" icon="x-circle">Turn it down</x-ds.button>
                        </div>
                    </form>
                @endif
            </x-ds.panel>
        @elseif ($exception->status === \App\Enums\ExceptionStatus::Resolved)
            <x-ds.alert tone="pos" title="Resolved: {{ $exception->resolution?->label() }}">Proposed by {{ $exception->proposer?->name ?? 'someone' }}, decided by {{ $exception->decider?->name }} on {{ $exception->decided_at?->setTimezone($tz)->format('j M Y, H:i') }}. {{ $exception->proposal_reason }} {{ $exception->decision_note }} @if ($exception->register_changed) The register was updated. @endif</x-ds.alert>
        @elseif ($exception->status === \App\Enums\ExceptionStatus::Open && $exception->decided_at !== null)
            <x-ds.alert tone="cau" title="A proposal was turned down">{{ $exception->decider?->name }} said: {{ $exception->decision_note }}</x-ds.alert>
        @endif

        @if ($canWork && $exception->status === \App\Enums\ExceptionStatus::Open)
            <x-ds.panel title="Propose how to close it">
                <form method="POST" action="{{ route('reconciliation.cases.propose', $exception) }}" class="rg-form">
                    @csrf
                    <x-ds.select label="Answer" name="resolution" :options="collect($resolutions)->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all()" placeholder="Choose one" required />
                    <x-ds.textarea label="Why" name="reason" rows="3" maxlength="500" required hint="What you found out. The person deciding reads this." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Propose it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($canWork)
            <x-ds.panel title="Owner and due date">
                <form method="POST" action="{{ route('reconciliation.cases.assign', $exception) }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.select label="Owner" name="owner_id" :options="$workers" placeholder="Nobody" :selected="$exception->owner_id" />
                        <x-ds.input label="Due on" name="due_on" type="date" :value="$exception->due_on?->toDateString()" />
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="check">Save</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="trail">
            <h2 id="trail">History</h2>
            @if ($history->isEmpty())
                <p class="ds-muted">Nothing has happened to this case yet.</p>
            @else
                <ol class="rc-history">
                    @foreach ($history as $h)
                        <li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace('_', ' ', str_replace('reconciliation.exception.', '', $h->action)) }}@if ($h->reason). {{ $h->reason }}@endif</li>
                    @endforeach
                </ol>
            @endif
        </section>
        <x-documents-panel :subject="$exception" />
    </div>
</x-account-layout>
