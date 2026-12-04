@php($pct = fn ($v) => $v === null ? 'No data' : rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.').'%')
@php($num = fn ($v) => $v === null ? 'No data' : $v)
@php($rand = fn (int $cents) => \App\Support\Cents::format($cents))
@php($change = fn ($t) => $t['change'] === null ? 'No earlier figure' : (($t['change'] > 0 ? '+' : '').$t['change']))
<x-account-layout>
    <x-slot:title>{{ $review->reference }}</x-slot:title>
    <x-slot:heading>{{ $review->year }} Q{{ $review->quarter }} service review</x-slot:heading>
    <x-slot:lead>{{ $review->reference }}, version {{ $review->version }}. {{ $review->status->label() }}. {{ $review->period_start->format('j M Y') }} to {{ $review->period_end->format('j M Y') }}.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('reviews.index')">All reviews</x-ds.button>
        <x-ds.button variant="quiet" icon="download" :href="route('reviews.export', $review)">Export CSV</x-ds.button>
    </x-slot:actions>

    <div class="rg-page rg-print">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @if ($review->status->value === 'signed_off')<x-ds.alert tone="info">Signed off by {{ $review->signer?->name }} on {{ $review->signed_off_at?->setTimezone($tz)->format('j M Y, H:i') }}. It cannot change. A later version would need a new quarter's figures.</x-ds.alert>@endif
        @if ($other->isNotEmpty())<p class="ds-muted">Other versions of this quarter: @foreach ($other as $o)<a href="{{ route('reviews.show', $o) }}">{{ $o->reference }} v{{ $o->version }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</p>@endif

        <section class="rg-section" aria-labelledby="r-service">
            <h2 id="r-service">Service levels</h2>
            <dl class="sp-readouts">
                <div><dt>Calls logged</dt><dd>{{ $num($m['calls']['total'] ?? 0) }}</dd></div>
                <div><dt>Measured against a target</dt><dd>{{ $num($m['service']['measured'] ?? 0) }}</dd></div>
                <div><dt>Answered in time</dt><dd>{{ $pct($m['service']['response_percent'] ?? null) }}</dd></div>
                <div><dt>Fixed in time</dt><dd>{{ $pct($m['service']['resolution_percent'] ?? null) }}</dd></div>
                <div><dt>Breaches</dt><dd>{{ $num($m['service']['breaches'] ?? 0) }}</dd></div>
                <div><dt>Escalations</dt><dd>{{ $num($m['calls']['escalations'] ?? 0) }}</dd></div>
                <div><dt>Reopened</dt><dd>{{ $num($m['calls']['reopened'] ?? 0) }}</dd></div>
                <div><dt>Availability</dt><dd>{{ isset($m['availability']['percent']) ? rtrim(rtrim(number_format($m['availability']['percent'], 3), '0'), '.').'%' : 'No record' }}</dd></div>@if (isset($m['availability']['downtime_minutes']))<div><dt>Downtime</dt><dd>{{ $m['availability']['downtime_minutes'] }} min</dd></div>@endif
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="r-trend">
            <h2 id="r-trend">Against Q{{ $m['previous']['quarter'] }} {{ $m['previous']['year'] }}</h2>
            <x-ds.table caption="Change since the previous quarter">
                <x-slot:head><tr><th scope="col">Measure</th><th scope="col" class="is-num">This quarter</th><th scope="col" class="is-num">Last quarter</th><th scope="col" class="is-num">Change</th></tr></x-slot:head>
                @foreach (['calls' => 'Calls logged', 'response_percent' => 'Answered in time (%)', 'resolution_percent' => 'Fixed in time (%)', 'breaches' => 'Breaches', 'satisfaction' => 'Average rating (1 to 5)', 'availability' => 'Available (%)'] as $key => $label)
                    @php($t = $m['trend'][$key] ?? ['now' => null, 'before' => null, 'change' => null])
                    <tr><th scope="row" data-label="Measure">{{ $label }}</th><td data-label="This quarter" class="is-num rg-code">{{ $num($t['now']) }}</td><td data-label="Last quarter" class="is-num rg-code">{{ $num($t['before']) }}</td><td data-label="Change" class="is-num rg-code">{{ $change($t) }}</td></tr>
                @endforeach
            </x-ds.table>
        </section>

        <section class="rg-section" aria-labelledby="r-incidents">
            <h2 id="r-incidents">Incidents, problems and ratings</h2>
            <dl class="sp-readouts">
                <div><dt>Incidents declared</dt><dd>{{ $num($m['incidents']['declared'] ?? 0) }}</dd></div>
                <div><dt>Incidents resolved</dt><dd>{{ $num($m['incidents']['resolved'] ?? 0) }}</dd></div>
                <div><dt>Hours to resolve an incident, on average</dt><dd>{{ $num($m['incidents']['mean_hours_to_resolve'] ?? null) }}</dd></div>
                <div><dt>Problems opened</dt><dd>{{ $num($m['problems']['opened'] ?? 0) }}</dd></div>
                <div><dt>Problems resolved</dt><dd>{{ $num($m['problems']['resolved'] ?? 0) }}</dd></div>
                <div><dt>Known errors</dt><dd>{{ $num($m['problems']['known_errors'] ?? 0) }}</dd></div>
                <div><dt>Calls rated</dt><dd>{{ $num($m['satisfaction']['rated'] ?? 0) }}</dd></div>
                <div><dt>Average rating (1 to 5)</dt><dd>{{ $num($m['satisfaction']['satisfaction_average'] ?? null) }}</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="r-contracts">
            <h2 id="r-contracts">Contracts and credits</h2>
            @if (empty($m['contracts']))
                <p class="ds-muted">No contract was running in this quarter.</p>
            @else
                @foreach ($m['contracts'] as $c)
                    <x-ds.table caption="{{ $c['reference'] }} {{ $c['title'] }}, {{ $c['vendor'] }}">
                        <x-slot:head><tr><th scope="col">Measure</th><th scope="col" class="is-num">Target</th><th scope="col" class="is-num">Attained</th><th scope="col" class="is-num">Credit owed</th><th scope="col">Note</th></tr></x-slot:head>
                        @foreach ($c['lines'] as $line)
                            <tr>
                                <th scope="row" data-label="Measure">{{ $line['label'] }}</th>
                                <td data-label="Target" class="is-num rg-code">{{ $pct($line['target']) }}</td>
                                <td data-label="Attained" class="is-num rg-code">{{ $pct($line['attained'] ?? null) }}</td>
                                <td data-label="Credit owed" class="is-num rg-code">{{ $rand((int) $line['credit_cents']) }}</td>
                                <td data-label="Note">{{ $line['note'] ?? '' }}</td>
                            </tr>
                        @endforeach
                    </x-ds.table>
                @endforeach
            @endif
        </section>

        <section class="rg-section" aria-labelledby="r-narrative">
            <h2 id="r-narrative">What it means</h2>
            @if ($edit)
                <form method="POST" action="{{ route('reviews.update', $review) }}" class="rg-form">
                    @csrf @method('PUT')
                    @foreach ($sections as $key => $label)
                        <x-ds.textarea :label="$label" :name="$key" :value="old($key, $review->narrative[$key] ?? '')" rows="4" maxlength="5000" :id="'n-'.$key" />
                    @endforeach
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the narrative</x-ds.button></div>
                </form>
            @else
                @foreach ($sections as $key => $label)
                    <h3>{{ $label }}</h3>
                    @if (($review->narrative[$key] ?? '') === '')<p class="ds-muted">Nothing was written.</p>@else<p>{!! nl2br(e($review->narrative[$key])) !!}</p>@endif
                @endforeach
            @endif
        </section>

        @if ($sign)
            <x-ds.panel title="Sign it off">
                <p>Signing makes the review final. Someone who did not make it must sign.</p>
                <form method="POST" action="{{ route('reviews.signoff', $review) }}" class="rg-form">@csrf<x-ds.button type="submit" icon="check-circle">Sign it off</x-ds.button></form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="r-history">
            <h2 id="r-history">History</h2>
            <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('review.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>@endforeach</ol>
        </section>
        <x-documents-panel :subject="$review" />
    </div>
</x-account-layout>
