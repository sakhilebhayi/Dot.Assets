<x-account-layout>
    <x-slot:title>Data quality</x-slot:title>
    <x-slot:heading>Data quality</x-slot:heading>
    <x-slot:lead>Checks over the live register. Every figure is a count of real assets; nothing is estimated.</x-slot:lead>

    <div class="rg-page">
        @if ($report['assets'] === 0)
            <x-ds.empty-state title="There is nothing to check yet" icon="box">Register assets, or import a register, and the checks appear here.</x-ds.empty-state>
        @else
            <section aria-labelledby="score-h" class="rg-section">
                <h2 id="score-h">Register quality: {{ $report['score'] === null ? 'not measured' : $report['score'].'%' }}</h2>
                <p class="rg-summary">{{ number_format($report['assets']) }} assets in the register. The score is the average of the parts that can be measured today.</p>
                <x-ds.table caption="The parts of the score" class="im-quality">
                    <x-slot:head><tr><th scope="col">Part</th><th scope="col" class="is-num">Score</th><th scope="col">How it is measured</th></tr></x-slot:head>
                    @foreach ($report['components'] as $c)
                        <tr>
                            <td data-label="Part">{{ $c['label'] }}</td>
                            <td data-label="Score" class="is-num rg-code">@if ($c['percent'] === null) Not measured @else {{ $c['percent'] }}% <meter min="0" max="100" value="{{ $c['percent'] }}" aria-label="{{ $c['label'] }} {{ $c['percent'] }} percent"></meter>@endif</td>
                            <td data-label="How it is measured">{{ $c['note'] }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
                @if ($report['financial']['batch'])<p class="ds-muted">Financial register: <a href="{{ route('imports.show', $report['financial']['batch']) }}">import {{ $report['financial']['batch'] }}</a>, as at {{ $report['financial']['as_at'] }}, {{ number_format($report['financial']['lines']) }} lines.</p>@endif
            </section>

            <section aria-labelledby="checks-h" class="rg-section">
                <h2 id="checks-h">Checks</h2>
                <x-ds.table caption="Each check and how many assets it finds">
                    <x-slot:head><tr><th scope="col">Check</th><th scope="col" class="is-num">Assets</th><th scope="col">What it means</th><th scope="col">Examples</th></tr></x-slot:head>
                    @foreach ($report['checks'] as $c)
                        <tr>
                            <td data-label="Check"><x-ds.badge :tone="['ok' => 'pos', 'info' => 'info', 'warn' => 'cau', 'crit' => 'crit'][$c['severity']]" :icon="['ok' => 'check-circle', 'info' => 'info', 'warn' => 'alert-triangle', 'crit' => 'x-octagon'][$c['severity']]">{{ ['ok' => 'Clear', 'info' => 'Note', 'warn' => 'Fix', 'crit' => 'Fix first'][$c['severity']] }}</x-ds.badge> {{ $c['label'] }}</td>
                            <td data-label="Assets" class="is-num rg-code">{{ number_format($c['count']) }}</td>
                            <td data-label="What it means">{{ $c['hint'] }}</td>
                            <td data-label="Examples">
                                @forelse ($c['examples'] as $e)<a class="rg-code" href="{{ route('assets.show', $e['id']) }}">{{ $e['number'] }}</a>@if (! $loop->last), @endif @empty<span class="ds-muted">{{ $c['count'] === 0 ? 'None' : 'Open the register to see them' }}</span>@endforelse
                                @if ($c['count'] > count($c['examples']) && $c['examples'] !== [])<span class="rg-sub">and {{ number_format($c['count'] - count($c['examples'])) }} more</span>@endif
                            </td>
                        </tr>
                    @endforeach
                </x-ds.table>
            </section>
        @endif
    </div>
</x-account-layout>
