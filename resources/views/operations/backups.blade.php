@php($fmt = fn (int $b) => $b >= 1048576 ? number_format($b / 1048576, 1).' MB' : number_format($b / 1024, 0).' KB')
<x-account-layout>
    <x-slot:title>Backups and recovery</x-slot:title>
    <x-slot:heading>Backups and recovery</x-slot:heading>
    <x-slot:lead>A copy of the database taken by the application itself and proved by restoring it into a temporary database: its file hash, every table's rows and every audit chain, link by link, must match what was backed up.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif

        <x-ds.alert tone="cau" title="A backup on this server is not a safe copy">These backups sit on the same host as the database. If the host is lost, so are they. Copying the <code>backups</code> folder to somewhere else (and the private files beside it) is something the owner arranges; see docs/ops/backup-restore.md.</x-ds.alert>
        @if ($cron['essential_only'] && in_array('Database backup and restore test', $cron['paused'], true))
            <x-ds.alert tone="crit" title="The nightly backup is switched off">The host runs only what sends mail or settles money, so no backup is taken by itself. Until the owner switches everything on (<code>DOT_CRON_ESSENTIAL_ONLY=false</code>), a backup is taken only when someone presses the button below or runs <code>php artisan assets:backup</code>.</x-ds.alert>
        @endif
        @unless ($sqlite)<x-ds.alert tone="cau" title="Not SQLite">Application backups are for SQLite. Here the host's own database backup (pg_dump) is the one that counts.</x-ds.alert>@endunless

        @if ($restore)
            <section class="rg-section" aria-labelledby="restore">
                <h2 id="restore">Last restore test: {{ $restore['ok'] ? 'passed' : 'FAILED' }}</h2>
                <p class="rg-summary">{{ $restore['file'] }}, run {{ \Carbon\CarbonImmutable::parse($restore['at'])->diffForHumans() }}.</p>
                <ul class="rg-history">@foreach ($restore['checks'] as $c)<li><x-ds.badge :tone="$c['ok'] ? 'pos' : 'crit'">{{ $c['ok'] ? 'Pass' : 'Fail' }}</x-ds.badge> {{ $c['name'] }}<span class="rg-sub">{{ $c['detail'] }}</span></li>@endforeach</ul>
            </section>
        @else
            <x-ds.empty-state title="No restore test yet" icon="shield-check">A backup that has never been restored is a hope, not a backup. Take one below, or run the test on the host.</x-ds.empty-state>
        @endif

        <section class="rg-section" aria-labelledby="copies">
            <h2 id="copies">Copies on this server</h2>
            @if (count($list) === 0)
                <x-ds.empty-state title="No backup yet" icon="shield-check">None has been taken.</x-ds.empty-state>
            @else
                <x-ds.table caption="Backups, newest first">
                    <x-slot:head><tr><th scope="col">File</th><th scope="col">Taken</th><th scope="col" class="is-num">Size</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($list as $b)
                        <tr>
                            <td data-label="File" class="rg-code">{{ $b['file'] }}</td><td data-label="Taken">{{ \Carbon\CarbonImmutable::parse($b['created_at'])->format('j M Y H:i') }} UTC</td><td data-label="Size" class="is-num rg-code">{{ $fmt($b['bytes']) }}</td>
                            @if ($manage)<td data-label="Actions"><form method="POST" action="{{ route('operations.backups.test') }}">@csrf<input type="hidden" name="file" value="{{ $b['file'] }}"><x-ds.button type="submit" variant="quiet" icon="shield-check">Test this one</x-ds.button></form></td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>

        @if ($manage && $sqlite)
            <x-ds.panel title="Take a backup now">
                <p class="rg-summary">It runs in the background, then is restore-tested. The newest {{ config('assets.operations.backup_keep') }} are kept.</p>
                <form method="POST" action="{{ route('operations.backups.take') }}">@csrf<x-ds.button type="submit" icon="shield-check">Take a backup</x-ds.button></form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
