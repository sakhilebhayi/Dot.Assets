@php($fmt = fn (int $b) => $b >= 1073741824 ? number_format($b / 1073741824, 2).' GB' : ($b >= 1048576 ? number_format($b / 1048576, 1).' MB' : number_format($b / 1024, 0).' KB'))
<x-account-layout>
    <x-slot:title>Storage and retention</x-slot:title>
    <x-slot:heading>Storage and retention</x-slot:heading>
    <x-slot:lead>What this organisation's private files take up, counted from the records that own them, and how long each kind is kept. A retention period of 0 keeps everything for ever, which is how every kind starts.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('quota_gb')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $level === null ? 'clear' : 'attention' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $fmt($total) }} of {{ $fmt($quota) }} used ({{ $percent }}%).{{ $level !== null ? ' Past the '.$level.'% warning.' : '' }}</span>
        </div>

        <section class="rg-section" aria-labelledby="where">
            <h2 id="where">Where it goes</h2>
            <x-chart.bars title="Storage by kind" :rows="collect($categories)->map(fn ($c) => ['label' => $c['label'], 'value' => $c['bytes'], 'shown' => $fmt($c['bytes']).', '.$c['files'].' '.\Illuminate\Support\Str::plural('file', $c['files'])])->values()->all()" unit="Used" group="Kind" />
        </section>

        <section class="rg-section" aria-labelledby="orphans">
            <h2 id="orphans">Files nobody owns</h2>
            <p class="rg-summary">{{ $orphanCount === 0 ? 'None found.' : $orphanCount.' '.\Illuminate\Support\Str::plural('file', $orphanCount).', '.$fmt($orphanBytes).', sit on the disk with no record that owns them (a failed upload, or something left by an old release).' }}
                Nothing is deleted from this page. On the host, <code>php artisan assets:storage-clean</code> lists them and <code>--apply</code> deletes those more than a day old.</p>
        </section>

        @if ($manage)
            <x-ds.panel title="Quota">
                <form method="POST" action="{{ route('operations.storage.quota') }}" class="rg-form">
                    @csrf @method('PUT')
                    <x-ds.input label="Quota (GB)" name="quota_gb" type="number" :value="old('quota_gb', round($quota / 1073741824, 2))" required hint="Warnings are sent to the administrators at 80% and 95%." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the quota</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="retention">
            <h2 id="retention">How long each kind is kept</h2>
            @if ($manage)<form method="POST" action="{{ route('operations.storage.retention') }}" class="rg-form">@csrf @method('PUT')@endif
            <x-ds.table caption="Retention periods in days; 0 keeps for ever">
                <x-slot:head><tr><th scope="col">Kind</th><th scope="col">What goes</th><th scope="col" class="is-num">Days</th></tr></x-slot:head>
                @foreach ($periods as $p)
                    <tr>
                        <td data-label="Kind">{{ $p['label'] }}</td><td data-label="What goes">{{ $p['note'] }}</td>
                        <td data-label="Days" class="is-num">@if ($manage)<x-ds.input :label="$p['label'].' (days)'" :name="'days['.$p['key'].']'" :id="'days-'.$p['key']" type="number" :value="$p['days']" />@else<span class="rg-code">{{ $p['days'] === 0 ? 'For ever' : $p['days'] }}</span>@endif</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <p class="rg-summary">The audit trail is append-only by design and is never pruned, so it has no period here; the audit entries that record exports are part of it. Deleting runs once a night, and only when the host runs everything (see Operations).</p>
            @if ($manage)<div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the periods</x-ds.button></div></form>@endif
        </section>
    </div>
</x-account-layout>
