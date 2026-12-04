<x-account-layout>
    <x-slot:title>Scheduled imports</x-slot:title>
    <x-slot:heading>Scheduled imports</x-slot:heading>
    <x-slot:lead>A source fetches one file on a schedule, from an SFTP server or an https export, and hands it to the same import as an upload, as the person who set it up. It stops there: a person still submits the checked file and a second person approves it, so a fetched file never changes the register by itself. Every source starts off.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @foreach (['name', 'driver', 'kind', 'template_id', 'frequency', 'host', 'port', 'username', 'auth', 'secret', 'host_key', 'remote_path', 'url'] as $field)
            @error($field)<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @endforeach
        @unless ($sftpInstalled)<x-ds.alert tone="cau" title="No SFTP client on this host">An SFTP source can be set up but not switched on until an SFTP client library is installed (see the P11 report). An https export works now.</x-ds.alert>@endunless

        @if ($sources->isEmpty())
            <x-ds.empty-state title="No source yet" icon="upload">Set one up below.</x-ds.empty-state>
        @else
            <x-ds.table caption="Import sources">
                <x-slot:head><tr><th scope="col">Name</th><th scope="col">From</th><th scope="col">How often</th><th scope="col">State</th><th scope="col">Last fetch</th></tr></x-slot:head>
                @foreach ($sources as $s)
                    <tr>
                        <td data-label="Name"><a href="{{ route('sources.show', $s) }}">{{ $s->name }}</a></td>
                        <td data-label="From" class="rg-code">{{ $s->driver === 'sftp' ? 'sftp://'.$s->host : parse_url((string) $s->url, PHP_URL_HOST) }}</td>
                        <td data-label="How often">{{ $frequencies[$s->frequency] ?? $s->frequency }}</td>
                        <td data-label="State"><x-ds.badge :tone="$s->active ? 'pos' : 'neutral'">{{ $s->active ? 'On' : 'Off' }}</x-ds.badge></td>
                        <td data-label="Last fetch">{{ $s->last_run_at?->setTimezone(config('app.timezone'))->format('j M Y, H:i') ?? 'Never' }} @if ($s->last_status)<span class="rg-sub">{{ $s->last_status }}</span>@endif</td>
                    </tr>
                @endforeach
            </x-ds.table>
        @endif

        @if ($manage)
            <x-ds.panel title="Set up a source">
                <form method="POST" action="{{ route('sources.store') }}" class="rg-form">
                    @csrf
                    @include('integrations.sources._form', ['source' => null])
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Set it up (it starts off)</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
