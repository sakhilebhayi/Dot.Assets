<x-account-layout>
    <x-slot:title>{{ $source->name }}</x-slot:title>
    <x-slot:heading>{{ $source->name }}</x-slot:heading>
    <x-slot:lead>{{ $source->driver === 'sftp' ? 'SFTP: '.$source->host.$source->remote_path : 'https: '.parse_url((string) $source->url, PHP_URL_HOST) }}, {{ strtolower($frequencies[$source->frequency] ?? '') }}. {{ $source->active ? 'It is on.' : 'It is off.' }}</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @foreach (['source', 'name', 'driver', 'kind', 'template_id', 'frequency', 'host', 'port', 'username', 'auth', 'secret', 'host_key', 'remote_path', 'url'] as $field)
            @error($field)<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @endforeach
        @if ($source->last_status === 'failed')<x-ds.alert tone="crit" title="The last fetch failed">{{ $source->last_message }}</x-ds.alert>@endif

        @if ($manage)
            <x-ds.panel title="State">
                <div class="rg-form__buttons">
                    <form method="POST" action="{{ route('sources.run', $source) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="download">Fetch now</x-ds.button></form>
                    @if ($source->active)
                        <form method="POST" action="{{ route('sources.deactivate', $source) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="ban">Switch off</x-ds.button></form>
                    @else
                        <form method="POST" action="{{ route('sources.activate', $source) }}">@csrf<x-ds.button type="submit" icon="check">Switch on</x-ds.button></form>
                    @endif
                </div>
                <p class="rg-sub">It runs as you: it only works while you may upload imports for the whole organisation.</p>
            </x-ds.panel>

            <x-ds.panel title="Change it">
                <form method="POST" action="{{ route('sources.update', $source) }}" class="rg-form">
                    @csrf @method('PUT')
                    @include('integrations.sources._form', ['source' => $source])
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                </form>
                <x-ds.button variant="quiet" icon="trash" data-dialog-open="remove-source">Remove this source</x-ds.button>
                <x-ds.confirm-dialog id="remove-source" title="Remove {{ $source->name }}?" :action="route('sources.destroy', $source)" method="DELETE" confirm-label="Remove source">The source and its fetch log are deleted, with the password or key it held. Imports it already fetched stay on the Imports page. This cannot be undone.</x-ds.confirm-dialog>
            </x-ds.panel>
        @endif

        <x-ds.panel title="What it fetched">
            @if ($runs->isEmpty())
                <p class="ds-muted">Nothing has been fetched yet.</p>
            @else
                <x-ds.table caption="The last 30 fetches">
                    <x-slot:head><tr><th scope="col">When</th><th scope="col">Result</th><th scope="col" class="is-num">Size</th><th scope="col">Import</th></tr></x-slot:head>
                    @foreach ($runs as $r)
                        <tr>
                            <td data-label="When" class="rg-code">{{ $r->created_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}</td>
                            <td data-label="Result"><x-ds.badge :tone="$r->status === 'fetched' ? 'pos' : ($r->status === 'failed' ? 'crit' : 'neutral')">{{ ucfirst(str_replace('_', ' ', $r->status)) }}</x-ds.badge> <span class="rg-sub">{{ $r->message }}</span></td>
                            <td data-label="Size" class="is-num rg-code">{{ $r->bytes > 0 ? number_format($r->bytes / 1024).' KB' : '' }}</td>
                            <td data-label="Import">@if ($r->batch_id)<a href="{{ route('imports.show', $r->batch_id) }}">Open it</a>@endif</td>
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </x-ds.panel>
    </div>
</x-account-layout>
