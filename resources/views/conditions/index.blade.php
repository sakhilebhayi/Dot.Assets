@php
    $tz = config('app.timezone');
    $tabs = ['due' => 'Due ('.number_format($summary['due']).')', 'deteriorated' => 'Dropped ('.number_format($summary['deteriorated']).')', 'recent' => 'Recent assessments'];
    $label = fn (\App\Enums\AssetCondition $c) => $scale->label($c);
@endphp
<x-account-layout>
    <x-slot:title>Condition</x-slot:title>
    <x-slot:heading>Condition</x-slot:heading>
    <x-slot:lead>What state the assets are in, what is due to be looked at again, and what has got worse since the last look.</x-slot:lead>
    <x-slot:actions>@if ($canConfigure)<x-ds.button variant="quiet" icon="sliders" :href="route('conditions.settings')">Scale and schedule</x-ds.button>@endif</x-slot:actions>

    <div class="rg-page">
        @if ($summary['total'] === 0)
            <x-ds.empty-state title="No assets to assess" icon="box">Condition is counted over the assets in the register. Register or import some first.</x-ds.empty-state>
        @else
            <div class="cr-state" data-state="{{ $summary['due'] + $summary['deteriorated'] > 0 ? 'attention' : 'clear' }}" role="status">
                <span class="cr-state__lamp" aria-hidden="true"></span>
                <span class="cr-state__text">{{ $summary['due'] > 0 ? number_format($summary['due']).' due for an assessment.' : 'Nothing is due for an assessment.' }}@if ($summary['deteriorated'] > 0) {{ number_format($summary['deteriorated']) }} dropped by {{ $settings->deterioration_steps }} or more steps at the last one.@endif</span>
                <span class="cr-state__note">{{ number_format($summary['never']) }} never assessed</span>
            </div>

            <dl class="rg-facts" aria-label="Assets by condition">
                @foreach (\App\Enums\AssetCondition::cases() as $c)
                    <div><dt>{{ $label($c) }}</dt><dd class="is-num">{{ number_format($summary['by_condition'][$c->value]) }}@if (! $scale->enabled($c))<span class="rg-sub">Not offered</span>@endif</dd></div>
                @endforeach
            </dl>
        @endif

        <nav class="rg-tabs" aria-label="Condition lists">
            @foreach ($tabs as $key => $text)<a href="{{ route('conditions.index', ['view' => $key]) }}" @if ($view === $key) aria-current="page" @endif>{{ $text }}</a>@endforeach
        </nav>

        @if ($rows->isEmpty())
            @if ($view === 'due')<x-ds.empty-state title="Nothing is due" icon="check-circle">Every asset on a schedule has been assessed within its interval.</x-ds.empty-state>
            @elseif ($view === 'deteriorated')<x-ds.empty-state title="Nothing has dropped" icon="check-circle">No latest assessment fell by {{ $settings->deterioration_steps }} or more steps.</x-ds.empty-state>
            @else<x-ds.empty-state title="No assessments yet" icon="sliders">Each assessment is listed here, with who made it and what they found.</x-ds.empty-state>@endif
        @elseif ($view === 'due')
            <x-ds.table caption="Assets due for an assessment, never assessed first">
                <x-slot:head><tr><th scope="col">Asset</th><th scope="col">Condition</th><th scope="col">Last assessed</th><th scope="col">Every</th><th scope="col"><span class="ds-visually-hidden">Action</span></th></tr></x-slot:head>
                @foreach ($rows as $asset)
                    @php($months = $asset->category?->assessment_interval_months ?? $settings->default_assessment_months)
                    <tr>
                        <td data-label="Asset"><a href="{{ route('assets.show', $asset) }}">{{ $asset->asset_number }}</a><span class="rg-sub">{{ $asset->description }}</span></td>
                        <td data-label="Condition">{{ $label($asset->condition) }}</td>
                        <td data-label="Last assessed" class="rg-code">{{ $asset->last_assessed_on?->format('j M Y') ?? 'Never' }}</td>
                        <td data-label="Every" class="rg-code">{{ $months }} months</td>
                        <td data-label="Action">@can('create', [\App\Models\ConditionAssessment::class, $asset])<x-ds.button variant="quiet" size="sm" icon="check" :href="route('conditions.assess', $asset)">Assess</x-ds.button>@endcan</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$rows" />
        @else
            <x-ds.table caption="{{ $view === 'recent' ? 'Recent assessments' : 'Assets whose latest assessment dropped' }}">
                <x-slot:head><tr><th scope="col">Asset</th><th scope="col">Found</th><th scope="col">Before</th><th scope="col">On</th><th scope="col">By</th><th scope="col">Notes</th></tr></x-slot:head>
                @foreach ($rows as $a)
                    <tr>
                        <td data-label="Asset"><a href="{{ route('conditions.assess', $a->asset_id) }}">{{ $a->asset?->asset_number }}</a><span class="rg-sub">{{ $a->asset?->description }}</span></td>
                        <td data-label="Found">{{ $label($a->condition) }} @if ($a->deteriorated)<x-ds.badge tone="cau">Dropped</x-ds.badge>@endif</td>
                        <td data-label="Before">{{ $a->previous_condition ? $label($a->previous_condition) : 'Not recorded' }}</td>
                        <td data-label="On" class="rg-code">{{ $a->assessed_on->format('j M Y') }}</td>
                        <td data-label="By">{{ $a->assessor?->name }}</td>
                        <td data-label="Notes">{{ $a->notes }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$rows" />
        @endif
    </div>
</x-account-layout>
