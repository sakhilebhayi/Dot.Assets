@php
    $pct = fn ($v) => $v === null ? 'No data yet' : $v.'%';
    $v = $d['verification'];
@endphp
<x-account-layout>
    <x-slot:title>Governance</x-slot:title>
    <x-slot:heading>Governance</x-slot:heading>
    <x-slot:lead>Where the service stands, counted from the records. A figure with nothing behind it says so; none is estimated.</x-slot:lead>

    <div class="rg-page">
        <section class="rg-section" aria-labelledby="g-service">
            <div class="rg-section__head"><h2 id="g-service">Service levels, last {{ $d['sla']['days'] }} days</h2>@can('viewAny', \App\Models\SlaReview::class)<x-ds.button variant="quiet" icon="calendar" :href="route('reviews.index')">Quarterly reviews</x-ds.button>@endcan</div>
            <dl class="sp-readouts">
                <div><dt>Calls answered in time</dt><dd>{{ $pct($d['sla']['response_percent']) }}</dd></div>
                <div><dt>Calls fixed in time</dt><dd>{{ $pct($d['sla']['resolution_percent']) }}</dd></div>
                <div><dt>The target</dt><dd>{{ $d['sla']['target'] === null ? 'Not set' : $d['sla']['target'].'%' }}</dd></div>
                <div><dt>Calls measured</dt><dd>{{ $d['sla']['measured'] }}</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="g-recon">
            <div class="rg-section__head"><h2 id="g-recon">Reconciliation</h2>@can('viewAny', \App\Models\ReconciliationRun::class)<x-ds.button variant="quiet" icon="receipt" :href="route('reconciliation.index')">Reconciliation</x-ds.button>@endcan</div>
            <dl class="sp-readouts">
                <div><dt>Open exceptions</dt><dd>{{ $d['exceptions']['open'] }}</dd></div>
                <div><dt>Past their due date</dt><dd>{{ $d['exceptions']['overdue'] }}</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="g-verify">
            <h2 id="g-verify">Verification coverage</h2>
            @if ($v === null)
                <p class="ds-muted">No verification project has started, so there is no coverage to report.</p>
            @else
                <dl class="sp-readouts">
                    <div><dt>Project</dt><dd><a href="{{ route('verification.show', $v['project']) }}">{{ $v['project']->name }}</a></dd></div>
                    <div><dt>Seen</dt><dd>{{ $v['counts']['percent'] }}%</dd></div>
                    <div><dt>Verified present</dt><dd>{{ $v['counts']['verified'] }} of {{ $v['counts']['expected'] }}</dd></div>
                    <div><dt>Not found</dt><dd>{{ $v['counts']['not_found'] }}</dd></div>
                </dl>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="g-change">
            <div class="rg-section__head"><h2 id="g-change">Change, last 90 days</h2>@can('viewAny', \App\Models\ChangeRequest::class)<x-ds.button variant="quiet" icon="edit" :href="route('changes.index')">Changes</x-ds.button>@endcan</div>
            <dl class="sp-readouts">
                <div><dt>Changes that went well</dt><dd>{{ $d['changes']['percent'] === null ? 'No reviews yet' : $d['changes']['percent'].'%' }}</dd></div>
                <div><dt>Reviewed</dt><dd>{{ $d['changes']['reviewed'] }}</dd></div>
                <div><dt>Failed or rolled back</dt><dd>{{ $d['changes']['failed'] }}</dd></div>
                <div><dt>Waiting for a decision</dt><dd>{{ $d['changes']['waiting'] }}</dd></div>
                <div><dt>Open</dt><dd>{{ $d['changes']['open'] }}</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="g-trust">
            <h2 id="g-trust">Trust in the records</h2>
            <dl class="sp-readouts">
                <div><dt>Data quality</dt><dd>{{ $d['quality']['score'] === null ? ($d['quality']['assets'] === 0 ? 'No assets yet' : 'No score') : $d['quality']['score'].'%' }}</dd></div>
                <div><dt>Audit chain</dt><dd>@if ($d['audit'] === null) Never checked @else {{ $d['audit']['ok'] ? 'Intact' : 'Broken' }}@endif</dd></div>
                @if ($d['audit'])<div><dt>Last checked</dt><dd>{{ $d['audit']['at']->setTimezone($tz)->format('j M Y, H:i') }}, {{ $d['audit']['checked'] }} entries</dd></div>@endif
            </dl>
            @if ($d['audit'] === null)<p class="ds-muted">The chain is checked from the audit trail page.</p>@endif
        </section>

        <section class="rg-section" aria-labelledby="g-contracts">
            <div class="rg-section__head"><h2 id="g-contracts">Contracts</h2>@can('viewAny', \App\Models\SlaContract::class)<x-ds.button variant="quiet" icon="card" :href="route('contracts.index')">Contracts</x-ds.button>@endcan</div>
            <dl class="sp-readouts">
                <div><dt>Active</dt><dd>{{ $d['contracts_active'] }}</dd></div>
                <div><dt>In their renewal notice period</dt><dd>{{ $d['renewals'] }}</dd></div>
            </dl>
        </section>
    </div>
</x-account-layout>
