<x-account-layout>
    <x-slot:title>Webhooks</x-slot:title>
    <x-slot:heading>Webhooks</x-slot:heading>
    <x-slot:lead>A webhook tells another system when something happens. It carries only the event, the time and the kind and number of the thing, never names or values: the receiver asks the API for the rest, with a token that must be allowed to see it. Every delivery is signed so the receiver can check it came from here.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('name')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('url')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('events')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @if ($secret)
            <x-ds.panel title="The signing secret for “{{ $created->name }}”">
                <p>Copy it now and give it to the receiver. It is shown once.</p>
                <p><code class="rg-code" data-copy-source>{{ $secret }}</code></p>
                <p><a href="{{ route('webhooks.show', $created) }}">Next: send a test, then switch it on</a></p>
            </x-ds.panel>
        @endif

        @if ($webhooks->isEmpty())
            <x-ds.empty-state title="No webhook yet" icon="sliders">Set one up below. It starts switched off.</x-ds.empty-state>
        @else
            <x-ds.table caption="Webhooks">
                <x-slot:head><tr><th scope="col">Name</th><th scope="col">Sends to</th><th scope="col" class="is-num">Events</th><th scope="col">State</th><th scope="col">Last delivery</th></tr></x-slot:head>
                @foreach ($webhooks as $w)
                    <tr>
                        <td data-label="Name"><a href="{{ route('webhooks.show', $w) }}">{{ $w->name }}</a></td>
                        <td data-label="Sends to" class="rg-code">{{ parse_url($w->url, PHP_URL_HOST) }}</td>
                        <td data-label="Events" class="is-num rg-code">{{ count($w->events) }}</td>
                        <td data-label="State"><x-ds.badge :tone="$w->active ? 'pos' : ($w->disabled_reason ? 'crit' : 'neutral')">{{ $w->active ? 'On' : ($w->disabled_reason ? 'Switched off by failures' : 'Off') }}</x-ds.badge></td>
                        <td data-label="Last delivery">{{ $w->last_delivery_at?->setTimezone(config('app.timezone'))->format('j M Y, H:i') ?? 'Never' }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
        @endif

        @if ($manage)
            <x-ds.panel title="Set up a webhook">
                <form method="POST" action="{{ route('webhooks.store') }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Name" name="name" id="wh-name" required maxlength="120" hint="Who gets it, such as “Finance system”." />
                    <x-ds.input label="Address" name="url" id="wh-url" type="url" required maxlength="500" hint="A full https:// address on a public host name, port 443 or 8443." />
                    <fieldset>
                        <legend>Tell it when</legend>
                        @foreach ($events as $key => $label)
                            <x-ds.checkbox name="events[]" :value="$key" :id="'ev-'.str_replace('.', '-', $key)" :label="$label" :hint="$key" :checked="in_array($key, (array) old('events', []), true)" />
                        @endforeach
                    </fieldset>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Set it up (it starts off)</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
