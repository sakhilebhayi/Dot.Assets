<x-account-layout>
    <x-slot:title>{{ $webhook->name }}</x-slot:title>
    <x-slot:heading>{{ $webhook->name }}</x-slot:heading>
    <x-slot:lead>Sends to {{ parse_url($webhook->url, PHP_URL_HOST) }}. {{ $webhook->active ? 'It is on.' : 'It is off.' }} {{ $webhook->disabled_reason }}</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('webhook')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('url')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('events')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @if ($secret)
            <x-ds.panel title="Your new signing secret">
                <p>Copy it now. It is shown once. The old secret keeps signing for {{ config('assets.webhooks.secret_overlap_hours') }} hours, so the receiver can change over without missing an event.</p>
                <p><code class="rg-code" data-copy-source>{{ $secret }}</code></p>
            </x-ds.panel>
        @endif

        @if ($manage)
            <x-ds.panel title="State">
                <div class="rg-form__buttons">
                    <form method="POST" action="{{ route('webhooks.ping', $webhook) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="arrow-right">Send a test</x-ds.button></form>
                    @if ($webhook->active)
                        <form method="POST" action="{{ route('webhooks.deactivate', $webhook) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="ban">Switch off</x-ds.button></form>
                    @else
                        <form method="POST" action="{{ route('webhooks.activate', $webhook) }}">@csrf<x-ds.button type="submit" icon="check">Switch on</x-ds.button></form>
                    @endif
                    <form method="POST" action="{{ route('webhooks.rotate', $webhook) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="lock">Make a new secret</x-ds.button></form>
                </div>
            </x-ds.panel>

            <x-ds.panel title="Change it">
                <form method="POST" action="{{ route('webhooks.update', $webhook) }}" class="rg-form">
                    @csrf @method('PUT')
                    <x-ds.input label="Name" name="name" id="wh-name" required maxlength="120" :value="old('name', $webhook->name)" />
                    <x-ds.input label="Address" name="url" id="wh-url" type="url" required maxlength="500" :value="old('url', $webhook->url)" hint="A full https:// address on a public host name, port 443 or 8443." />
                    <fieldset>
                        <legend>Tell it when</legend>
                        @foreach ($events as $key => $label)
                            <x-ds.checkbox name="events[]" :value="$key" :id="'ev-'.str_replace('.', '-', $key)" :label="$label" :hint="$key" :checked="in_array($key, (array) old('events', $webhook->events), true)" />
                        @endforeach
                    </fieldset>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                </form>
                <x-ds.button variant="quiet" icon="trash" data-dialog-open="remove-webhook">Remove this webhook</x-ds.button>
                <x-ds.confirm-dialog id="remove-webhook" title="Remove {{ $webhook->name }}?" :action="route('webhooks.destroy', $webhook)" method="DELETE" confirm-label="Remove webhook">The webhook and its delivery log are deleted. This cannot be undone.</x-ds.confirm-dialog>
            </x-ds.panel>
        @endif

        <x-ds.panel title="How to check a delivery">
            <p>Each request has <span class="rg-code">X-Dot-Signature: t=&lt;time&gt;,v1=&lt;signature&gt;</span>. Compute HMAC-SHA256 of <span class="rg-code">&lt;time&gt;.&lt;the raw body&gt;</span> with the secret and compare it with each <span class="rg-code">v1</span>; reject it if the time is more than five minutes old. <span class="rg-code">X-Dot-Delivery</span> is a unique id: ignore one you have seen. Answer with any 2xx within {{ config('assets.webhooks.timeout_seconds') }} seconds.</p>
        </x-ds.panel>

        <x-ds.panel title="Recent deliveries">
            @if ($deliveries->isEmpty())
                <p class="ds-muted">Nothing has been sent yet.</p>
            @else
                <x-ds.table caption="The last 50 deliveries">
                    <x-slot:head><tr><th scope="col">When</th><th scope="col">Event</th><th scope="col">Result</th><th scope="col" class="is-num">Tries</th></tr></x-slot:head>
                    @foreach ($deliveries as $d)
                        <tr>
                            <td data-label="When" class="rg-code">{{ $d->created_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}</td>
                            <td data-label="Event" class="rg-code">{{ $d->event }}</td>
                            <td data-label="Result"><x-ds.badge :tone="$d->status === 'sent' ? 'pos' : ($d->status === 'failed' ? 'crit' : 'neutral')">{{ ucfirst($d->status) }}</x-ds.badge> <span class="rg-sub">{{ $d->response_code }} {{ $d->error }}</span></td>
                            <td data-label="Tries" class="is-num rg-code">{{ $d->attempts }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </x-ds.panel>
    </div>
</x-account-layout>
