@php
    $tz = config('app.timezone');
    $m = fn ($c) => $c === null ? '' : \App\Support\Cents::format((int) $c);
    $summary = $run->summary ?? [];
    $tone = ['queued' => 'neutral', 'running' => 'info', 'completed' => 'cau', 'failed' => 'crit', 'approved' => 'pos'][$run->status->value];
    $sevTone = ['crit' => 'crit', 'warn' => 'cau', 'info' => 'neutral'];
    $tabLink = fn (string $t) => route('reconciliation.runs.show', ['run' => $run, 'tab' => $t] + ($t === 'cases' ? $filters : []));
@endphp
<x-account-layout>
    <x-slot:title>{{ $run->label() }}</x-slot:title>
    <x-slot:heading>{{ $run->label() }}</x-slot:heading>
    <x-slot:lead>Period {{ $run->period_start->format('j M Y') }} to {{ $run->period_end->format('j M Y') }}. Made from {{ $run->financialBatch?->original_name ?? 'the financial register' }}@if ($run->verificationProject), with the verification project {{ $run->verificationProject->name }}@endif, by {{ $run->starter?->name }}.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('reconciliation.index')">All runs</x-ds.button>
        @if ($can['export'] && $run->isFinished())
            <x-ds.button variant="quiet" icon="download" :href="route('reconciliation.runs.export', $run)">Cases as CSV</x-ds.button>
        @endif
    </x-slot:actions>

    <div class="rg-page" @if ($progress['busy']) data-poll-url="{{ route('reconciliation.runs.status', $run) }}" data-poll-status="{{ $run->status->value }}" @endif>
        <div class="im-state" role="status" aria-live="polite">
            <x-ds.badge :tone="$tone">{{ $run->status->label() }}</x-ds.badge>
            @if ($progress['busy'])
                <span><span data-poll-phase>{{ $progress['phase'] ?? 'Waiting for a worker' }}</span>. <span class="rg-code" data-poll-done>{{ number_format($progress['done']) }}</span> lines read so far. This page updates by itself.</span>
            @endif
        </div>

        @if ($run->status === \App\Enums\RunStatus::Failed)
            <x-ds.alert tone="crit" title="The run failed">{{ $run->message }} Nothing it found was kept. Start it again from the list of runs.</x-ds.alert>
        @endif
        @if ($run->isSignedOff())
            <x-ds.alert tone="pos" title="Signed off">Signed off on {{ $run->approved_at?->setTimezone($tz)->format('j M Y, H:i') }}. {{ $run->approval_note }} Nothing in this run can change now; a re-run makes a new version.</x-ds.alert>
        @endif
        @if ($newer)
            <x-ds.alert tone="info" title="A newer version exists">Version {{ $newer->version }} of this run replaced the cases this one left open. <a href="{{ route('reconciliation.runs.show', $newer) }}">Open version {{ $newer->version }}</a>.</x-ds.alert>
        @endif
        @if (session('bulk_failed'))
            <x-ds.alert tone="cau" title="Some cases were refused">
                <ul>@foreach (session('bulk_failed') as $ref => $why)<li><strong>{{ $ref }}</strong>: {{ $why }}</li>@endforeach</ul>
            </x-ds.alert>
        @endif
        @error('signoff')<x-ds.alert tone="crit" title="Not signed off">{{ $message }}</x-ds.alert>@enderror
        @error('case')<x-ds.alert tone="crit">{{ $message }}</x-ds.alert>@enderror

        @if ($run->isFinished())
            <dl class="rg-facts">
                <div><dt>Assets looked at</dt><dd class="is-num">{{ number_format($summary['assets'] ?? 0) }}</dd></div>
                <div><dt>Financial lines</dt><dd class="is-num">{{ number_format($summary['finance_lines'] ?? 0) }}</dd></div>
                <div><dt>Matched</dt><dd class="is-num">{{ number_format($summary['matched'] ?? 0) }}</dd></div>
                <div><dt>Cases</dt><dd class="is-num">{{ number_format($counts['total'] - $counts['by_status']['superseded']) }}</dd></div>
                <div><dt>Still open</dt><dd class="is-num">{{ number_format($counts['by_status']['open']) }}</dd></div>
                <div><dt>Waiting for a decision</dt><dd class="is-num">{{ number_format($counts['by_status']['proposed']) }}</dd></div>
                <div><dt>Past their due date</dt><dd class="is-num">{{ number_format($counts['overdue']) }}</dd></div>
                <div><dt>With nobody</dt><dd class="is-num">{{ number_format($counts['unassigned']) }}</dd></div>
            </dl>

            @if (($summary['possible']['skipped'] ?? false))
                <x-ds.alert tone="cau" title="Possible matches were not looked for">Too many assets and financial lines were left over (more than {{ number_format(\App\Services\Reconciliation\Reconciler::FUZZY_CAP) }} on a side) for a fair comparison. Fix the biggest differences and run again.</x-ds.alert>
            @endif
            @if (! empty($summary['rollforward']['note']))
                <x-ds.alert tone="info">{{ $summary['rollforward']['note'] }}</x-ds.alert>
            @endif

            <nav class="rg-tabs" aria-label="Parts of this run">
                <a href="{{ $tabLink('cases') }}" @if ($tab === 'cases') aria-current="page" @endif>Cases</a>
                <a href="{{ $tabLink('rollforward') }}" @if ($tab === 'rollforward') aria-current="page" @endif>Ledger roll-forward</a>
                <a href="{{ $tabLink('additions') }}" @if ($tab === 'additions') aria-current="page" @endif>This year's additions</a>
            </nav>

            @if ($tab === 'cases')
                <form method="GET" action="{{ route('reconciliation.runs.show', $run) }}" class="rg-filters" aria-label="Filter the cases">
                    <div class="rg-filters__grid">
                        <x-ds.select label="Kind" name="class" :options="collect($classes)->mapWithKeys(fn ($c) => [$c->value => $c->label().' ('.($counts['active_by_class'][$c->value] ?? 0).')'])->filter(fn ($l, $v) => ($counts['active_by_class'][$v] ?? 0) > 0 || ($filters['class'] ?? null) === $v)->all()" placeholder="All kinds" :selected="$filters['class'] ?? null" />
                        <x-ds.select label="State" name="status" :options="collect($statuses)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" placeholder="All but replaced" :selected="$filters['status'] ?? null" />
                        <x-ds.select label="Owner" name="owner" :options="['none' => 'Nobody'] + $workers" placeholder="Anyone" :selected="$filters['owner'] ?? null" />
                        <x-ds.input label="Find" name="q" :value="$filters['q'] ?? ''" hint="A number, or EX-000123." />
                    </div>
                    <div class="rg-filters__row">
                        <x-ds.checkbox name="overdue" value="1" label="Past their due date" id="overdue" :checked="! empty($filters['overdue'])" />
                        <div class="rg-filters__buttons">
                            <x-ds.button type="submit" icon="filter">Filter</x-ds.button>
                            <x-ds.button variant="quiet" :href="route('reconciliation.runs.show', $run)">Clear</x-ds.button>
                        </div>
                    </div>
                </form>

                @if ($cases === null || $cases->isEmpty())
                    <x-ds.empty-state title="{{ $counts['total'] === 0 ? 'The register and finance agree' : 'No case matches' }}" icon="check-circle">
                        {{ $counts['total'] === 0 ? 'The run found nothing that differs beyond the tolerances in the rules.' : 'Nothing matches those filters. Clear them to see every case.' }}
                    </x-ds.empty-state>
                @else
                    <form method="POST" action="{{ route('reconciliation.runs.bulk', $run) }}" id="bulk">
                        @csrf
                        <x-ds.table caption="Cases of this run, the most serious first">
                            <x-slot:head><tr>
                                @if ($can['work'] || $can['decide'])<th scope="col"><span class="ds-visually-hidden">Tick</span></th>@endif
                                <th scope="col">Case</th><th scope="col">Kind</th><th scope="col">Asset or number</th><th scope="col" class="is-num">Register</th><th scope="col" class="is-num">Finance</th><th scope="col">Owner</th><th scope="col">Due</th><th scope="col">State</th>
                            </tr></x-slot:head>
                            @foreach ($cases as $c)
                                <tr>
                                    @if ($can['work'] || $can['decide'])<td data-label="Tick"><label class="ds-visually-hidden" for="pick-{{ $c->id }}">Tick {{ $c->reference() }}</label><input type="checkbox" id="pick-{{ $c->id }}" name="ids[]" value="{{ $c->id }}" @disabled(! $c->status->isActive() || $run->isSignedOff())></td>@endif
                                    <td data-label="Case" class="rc-nowrap"><a href="{{ route('reconciliation.cases.show', $c) }}">{{ $c->reference() }}</a></td>
                                    <td data-label="Kind"><x-ds.badge :tone="$sevTone[$c->class->severity()]">{{ $c->class->label() }}</x-ds.badge>@if ($c->confidence !== null && $c->class === \App\Enums\ReconClass::PossibleMatch)<span class="rg-sub">Confidence {{ $c->confidence }} of 100</span>@endif</td>
                                    <td data-label="Asset or number">@if ($c->asset_id)<a href="{{ route('assets.show', $c->asset_id) }}">{{ $c->asset_number }}</a>@else<span class="rg-code">{{ $c->asset_number }}</span>@endif</td>
                                    <td data-label="Register" class="is-num rg-code">{{ $m($c->register_cents) }}</td>
                                    <td data-label="Finance" class="is-num rg-code">{{ $m($c->finance_cents) }}</td>
                                    <td data-label="Owner">{{ $c->owner?->name ?? 'Nobody' }}</td>
                                    <td data-label="Due" class="rg-code">@if ($c->due_on){{ $c->due_on->format('j M Y') }}@if ($c->isOverdue())<span class="rg-sub">Past due</span>@endif @else - @endif</td>
                                    <td data-label="State">{{ $c->status->label() }}</td>
                                </tr>
                            @endforeach
                        </x-ds.table>

                        @if (! $run->isSignedOff() && ($can['work'] || $can['decide']))
                            <x-ds.panel title="Do the same to the cases you ticked">
                                <div class="rg-grid">
                                    <x-ds.select label="Action" name="action" id="bulk-action" :options="array_filter(['assign' => $can['work'] ? 'Give to someone' : null, 'propose' => $can['work'] ? 'Propose an answer' : null, 'approve' => $can['decide'] ? 'Approve the proposals' : null, 'reject' => $can['decide'] ? 'Turn the proposals down' : null])" />
                                    @if ($can['work'])
                                        <x-ds.select label="Give to" name="owner_id" id="bulk-owner" :options="$workers" placeholder="Nobody" />
                                        <x-ds.input label="Due on" name="due_on" id="bulk-due" type="date" />
                                        <x-ds.select label="Proposed answer" name="resolution" id="bulk-resolution" :options="collect($resolutions)->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all()" placeholder="Choose one" hint="Only answers that fit each case are accepted; the rest are listed as refused." />
                                        <x-ds.input label="Why" name="reason" id="bulk-reason" maxlength="500" hint="Needed to propose." />
                                    @endif
                                    <x-ds.input label="Note" name="note" id="bulk-note" maxlength="500" hint="Needed to turn proposals down." />
                                </div>
                                <x-ds.button type="submit" icon="check">Do it</x-ds.button>
                            </x-ds.panel>
                        @endif
                    </form>
                    <x-ds.pagination :paginator="$cases" />
                @endif

                <section class="rg-section" aria-labelledby="aging">
                    <h2 id="aging">How old the open cases are</h2>
                    <dl class="rg-facts">
                        @foreach ($aging as $bucket => $count)
                            <div><dt>{{ $bucket }}</dt><dd class="is-num">{{ number_format($count) }}</dd></div>
                        @endforeach
                    </dl>
                </section>

                @if ($run->status === \App\Enums\RunStatus::Completed && $can['signoff'])
                    <x-ds.panel title="Sign off this run">
                        <p class="ds-muted">Possible once every case is resolved. Someone other than {{ $run->starter?->name }}, who started it, signs it off; after that nothing in the run can change.</p>
                        <form method="POST" action="{{ route('reconciliation.runs.signoff', $run) }}" class="rg-form">
                            @csrf
                            <x-ds.input label="Note" name="note" maxlength="500" hint="Optional." />
                            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check-circle">Sign off</x-ds.button></div>
                        </form>
                    </x-ds.panel>
                @endif
            @elseif ($tab === 'rollforward')
                @if ($rollForward->isEmpty())
                    <x-ds.empty-state title="No ledger was used in this run" icon="receipt">Start a run with a general ledger or an annual financial statement to see its roll-forward here.</x-ds.empty-state>
                @else
                    <p class="ds-muted">Opening plus additions less disposals and depreciation must equal the closing balance. The general ledger's closing balance is also set against what the financial register and the asset register hold for the account.</p>
                    <x-ds.table caption="Ledger lines, checked">
                        <x-slot:head><tr><th scope="col">Source</th><th scope="col">Account and class</th><th scope="col" class="is-num">Opening</th><th scope="col" class="is-num">Additions</th><th scope="col" class="is-num">Disposals</th><th scope="col" class="is-num">Depreciation</th><th scope="col" class="is-num">Closing</th><th scope="col" class="is-num">Should be</th><th scope="col" class="is-num">Difference</th><th scope="col" class="is-num">Financial register</th><th scope="col" class="is-num">Asset register</th></tr></x-slot:head>
                        @foreach ($rollForward as $l)
                            <tr>
                                <td data-label="Source">{{ $l->source === 'general_ledger' ? 'General ledger' : 'Annual statement' }}</td>
                                <td data-label="Account and class"><span class="rg-code">{{ $l->gl_account }}</span><span class="rg-sub">{{ $l->asset_class }}</span></td>
                                <td data-label="Opening" class="is-num rg-code">{{ $m($l->opening_cents) }}</td>
                                <td data-label="Additions" class="is-num rg-code">{{ $m($l->additions_cents) }}</td>
                                <td data-label="Disposals" class="is-num rg-code">{{ $m($l->disposals_cents) }}</td>
                                <td data-label="Depreciation" class="is-num rg-code">{{ $m($l->depreciation_cents) }}</td>
                                <td data-label="Closing" class="is-num rg-code">{{ $m($l->closing_cents) }}</td>
                                <td data-label="Should be" class="is-num rg-code">{{ $m($l->expected_closing_cents) }}</td>
                                <td data-label="Difference" class="is-num rg-code">@if ($l->variance_cents !== 0)<x-ds.badge tone="crit">{{ $m($l->variance_cents) }}</x-ds.badge>@else Agrees @endif</td>
                                <td data-label="Financial register" class="is-num rg-code">{{ $m($l->finance_register_cents) }}</td>
                                <td data-label="Asset register" class="is-num rg-code">{{ $m($l->register_cents) }}</td>
                            </tr>
                        @endforeach
                    </x-ds.table>
                    @if ($can['export'])<x-ds.button variant="quiet" icon="download" :href="route('reconciliation.runs.export', ['run' => $run, 'part' => 'rollforward'])">Roll-forward as CSV</x-ds.button>@endif
                @endif
            @else
                @php($a = $summary['additions'] ?? null)
                @if ($a === null)
                    <x-ds.empty-state title="No additions were counted" icon="receipt">This run did not look at additions.</x-ds.empty-state>
                @else
                    <p class="ds-muted">Assets acquired from {{ \Illuminate\Support\Carbon::parse($a['period'][0])->format('j M Y') }} to {{ \Illuminate\Support\Carbon::parse($a['period'][1])->format('j M Y') }}, set against the ledger, the financial register and the verification results.</p>
                    <dl class="rg-facts">
                        <div><dt>Ledger additions</dt><dd class="is-num">{{ $a['ledger_cents'] === null ? 'No ledger' : $m($a['ledger_cents']) }}</dd></div>
                        <div><dt>Register additions</dt><dd class="is-num">{{ number_format($a['register_count']) }} for {{ $m($a['register_cents']) }}</dd></div>
                        <div><dt>Financial register additions</dt><dd class="is-num">{{ number_format($a['finance_count']) }} for {{ $m($a['finance_cents']) }}</dd></div>
                        <div><dt>Difference, register to ledger</dt><dd class="is-num">{{ $a['value_difference_cents'] === null ? 'No ledger' : $m($a['value_difference_cents']) }}</dd></div>
                        <div><dt>Verified</dt><dd class="is-num">{{ $a['verified'] === null ? 'No project' : number_format($a['verified']) }}</dd></div>
                        <div><dt>Not verified</dt><dd class="is-num">{{ $a['unverified'] === null ? 'No project' : number_format($a['unverified']) }}</dd></div>
                        <div><dt>Missing a financial record</dt><dd class="is-num">{{ number_format($a['missing_financial_record']) }}</dd></div>
                        <div><dt>Duplicates</dt><dd class="is-num">{{ number_format($a['duplicates']) }}</dd></div>
                    </dl>
                    <p><a href="{{ route('reconciliation.runs.show', ['run' => $run, 'class' => 'addition_not_in_finance']) }}">See the additions with no financial record</a></p>
                @endif
            @endif
        @endif
    </div>
</x-account-layout>
