@php($fmt = fn (int $b) => $b >= 1073741824 ? number_format($b / 1073741824, 2).' GB' : ($b >= 1048576 ? number_format($b / 1048576, 1).' MB' : number_format($b / 1024, 0).' KB'))
<x-account-layout>
    <x-slot:title>Operations</x-slot:title>
    <x-slot:heading>Operations</x-slot:heading>
    <x-slot:lead>Whether the service is up, whether the notices are arriving, how full the storage is and whether there is a backup that has been proven. Every figure comes from a record; where there is no record, the page says so.</x-slot:lead>

    <div class="rg-page">
        @php($ok = $current['alive'] && ($backup !== null) && ($restore['ok'] ?? false) && $failures === 0 && ($storageLevel === null))
        <div class="cr-state" data-state="{{ $ok ? 'clear' : 'attention' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $ok ? 'Everything that is measured is in order.' : 'Something needs a look: '.collect([
                ! $current['alive'] ? 'no recent sign of life' : null, $backup === null ? 'no backup yet' : null, ($backup !== null && ! ($restore['ok'] ?? false)) ? 'the last backup has no passing restore test' : null,
                $failures > 0 ? $failures.' failed '.\Illuminate\Support\Str::plural('notice', $failures) : null, $storageLevel !== null ? 'storage is '.$storageLevel.'% full' : null,
            ])->filter()->implode(', ').'.' }}</span>
        </div>

        <dl class="sp-readouts">
            <div><dt>Last sign of life</dt><dd>{{ $current['last_seen'] ? $current['minutes_ago'].' min ago' : 'None recorded' }}</dd></div>
            <div><dt>Available this month</dt><dd>{{ $month['percent'] === null ? 'No record' : rtrim(rtrim(number_format($month['percent'], 3), '0'), '.').'%' }}</dd></div>
            <div><dt>Storage used</dt><dd>{{ $storagePercent }}%</dd></div>
            <div><dt>Newest backup</dt><dd>{{ $backup ? \Carbon\CarbonImmutable::parse($backup['created_at'])->diffForHumans() : 'None' }}</dd></div>
            <div><dt>Notices sent, 7 days</dt><dd>{{ $sent }}</dd></div>
            <div><dt>Notices failed, 7 days</dt><dd>{{ $failures }}</dd></div>
        </dl>

        <section class="rg-section" aria-labelledby="cron">
            <h2 id="cron">What runs on the schedule</h2>
            @if ($cron['essential_only'])
                <x-ds.alert tone="cau" title="The host runs only what sends mail or settles money">These are paused until the owner switches everything on (<code>DOT_CRON_ESSENTIAL_ONLY=false</code>): {{ implode(', ', $cron['paused']) ?: 'nothing' }}. Until then there is no nightly backup, no capacity snapshot and nothing is pruned.</x-ds.alert>
            @else
                <p class="rg-summary">Everything on the schedule runs: {{ implode(', ', $cron['running']) }}.</p>
            @endif
            <p class="rg-summary">Running now: {{ implode(', ', $cron['running']) ?: 'nothing' }}.</p>
        </section>

        <nav class="rg-tabs" aria-label="Operations">
            <a href="{{ route('operations.availability') }}">Availability</a><a href="{{ route('operations.storage') }}">Storage and retention</a><a href="{{ route('operations.capacity') }}">Capacity</a>
            <a href="{{ route('operations.backups') }}">Backups and recovery</a><a href="{{ route('operations.notifications') }}">Notices</a>
            @can('viewAny', \App\Models\WorkOrder::class)<a href="{{ route('maintenance.index') }}">Maintenance</a>@endcan
            @if (auth()->user()->can('operations-manage'))<a href="{{ route('operations.settings') }}">Organisation settings</a>@endif
        </nav>
    </div>
</x-account-layout>
