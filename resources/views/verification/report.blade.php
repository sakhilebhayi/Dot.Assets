@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Close-out report: {{ $project->name }}</x-slot:title>
    <x-slot:heading>Close-out report</x-slot:heading>
    <x-slot:lead>{{ $project->name }}, {{ $project->period_start->format('j M Y') }} to {{ $project->period_end->format('j M Y') }}. Every figure is counted from the scans and discrepancies as they stand now.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('verification.show', $project)">The project</x-ds.button>
        <x-ds.button icon="download" :href="route('verification.export', $project)">Download as CSV</x-ds.button>
    </x-slot:actions>

    <div class="rg-page">
        @if (! $project->isReviewed())
            <x-ds.alert tone="cau" title="Not approved yet">{{ $project->status === \App\Enums\VerificationStatus::Closed ? 'Some discrepancies may still be open, so these figures can change.' : 'The project is still running, so these figures can change.' }}</x-ds.alert>
        @else
            <x-ds.alert tone="pos" title="Approved">The results were approved on {{ $project->reviewed_at->setTimezone($tz)->format('j M Y, H:i') }}. {{ $project->review_note }}</x-ds.alert>
        @endif

        <section class="rg-section" aria-labelledby="r-result">
            <h2 id="r-result">Result</h2>
            <dl class="rg-facts">
                <div><dt>Assets in scope</dt><dd class="is-num">{{ number_format($counts['expected']) }}</dd></div>
                <div><dt>Verified present</dt><dd class="is-num">{{ number_format($counts['verified']) }}</dd></div>
                <div><dt>Not found</dt><dd class="is-num">{{ number_format($counts['not_found']) }}</dd></div>
                <div><dt>Never scanned</dt><dd class="is-num">{{ number_format($counts['not_scanned']) }}</dd></div>
                <div><dt>Found, not in the register</dt><dd class="is-num">{{ number_format($counts['unregistered']) }}</dd></div>
                <div><dt>Found elsewhere</dt><dd class="is-num">{{ number_format($counts['moved']) }}</dd></div>
                <div><dt>Scanned</dt><dd class="is-num">{{ $counts['percent'] }}%</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="r-cond">
            <h2 id="r-cond">Condition of what was found</h2>
            <x-ds.table caption="Assets found present, by the condition the verifier recorded">
                <x-slot:head><tr><th scope="col">Condition</th><th scope="col" class="is-num">Assets</th></tr></x-slot:head>
                @foreach (\App\Enums\AssetCondition::cases() as $c)
                    <tr><td data-label="Condition">{{ $c->label() }}</td><td data-label="Assets" class="is-num rg-code">{{ number_format($counts['conditions'][$c->value] ?? 0) }}</td></tr>
                @endforeach
            </x-ds.table>
        </section>

        <section class="rg-section" aria-labelledby="r-disc">
            <h2 id="r-disc">Discrepancies</h2>
            <dl class="rg-facts">
                <div><dt>Open</dt><dd class="is-num">{{ number_format($counts['discrepancies']['open']) }}</dd></div>
                <div><dt>Accepted</dt><dd class="is-num">{{ number_format($counts['discrepancies']['accepted']) }}</dd></div>
                <div><dt>Resolved</dt><dd class="is-num">{{ number_format($counts['discrepancies']['resolved']) }}</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="r-who">
            <h2 id="r-who">Who scanned</h2>
            @if ($counts['verifiers'] === [])
                <p class="ds-muted">Nobody has scanned yet.</p>
            @else
                <x-ds.table caption="Scans by verifier">
                    <x-slot:head><tr><th scope="col">Verifier</th><th scope="col" class="is-num">Scans</th></tr></x-slot:head>
                    @foreach ($counts['verifiers'] as $v)
                        <tr><td data-label="Verifier">{{ $v['name'] }}</td><td data-label="Scans" class="is-num rg-code">{{ number_format($v['count']) }}</td></tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>
    </div>
</x-account-layout>
