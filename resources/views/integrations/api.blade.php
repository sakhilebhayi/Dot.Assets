<x-account-layout>
    <x-slot:title>API and tokens</x-slot:title>
    <x-slot:heading>API and tokens</x-slot:heading>
    <x-slot:lead>Read the register and the areas around it from another system, and register or change assets through the same approvals as the screens. A token belongs to one person and one organisation and can only do what that person may do.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('name')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('permissions')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('days')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        @if ($plain)
            <x-ds.panel title="Your new token">
                <p>Copy it now. It is shown once and cannot be read again; if you lose it, revoke it and make another.</p>
                <p><code class="rg-code" id="new-token" data-copy-source>{{ $plain }}</code></p>
                <p class="rg-sub">“{{ $created->name }}” works for {{ $created->expires_at?->diffForHumans(null, true) }}. Send it as <code>Authorization: Bearer &lt;token&gt;</code>.</p>
            </x-ds.panel>
        @endif

        <x-ds.panel title="Using the API">
            <x-ds.dl>
                <dt>Address</dt><dd class="rg-code">{{ $spec['servers'][0]['url'] }}</dd>
                <dt>Description</dt><dd><a href="{{ route('api.v1.openapi') }}">openapi.json</a> (OpenAPI 3.0, for generating a client)</dd>
                <dt>Limits</dt><dd>{{ config('assets.api.per_minute') }} requests a minute for each token, {{ config('assets.api.writes_per_minute') }} writes a minute. Pages hold up to 100 records.</dd>
                <dt>Errors</dt><dd>401 no or bad token, 403 the token or its owner may not, 404 not found or not yours to see, 422 a field was refused, 429 slow down.</dd>
            </x-ds.dl>
        </x-ds.panel>

        <x-ds.panel title="What it offers">
            <x-ds.table caption="API endpoints">
                <x-slot:head><tr><th scope="col">Method and path</th><th scope="col">What it does</th><th scope="col">Needs</th></tr></x-slot:head>
                @foreach ($spec['paths'] as $path => $methods)
                    @foreach ($methods as $method => $op)
                        <tr>
                            <td data-label="Method and path" class="rg-code">{{ strtoupper($method) }} /api/v1{{ $path }}</td>
                            <td data-label="What it does">{{ $op['summary'] }}<span class="rg-sub">{{ $op['description'] ?? '' }}</span></td>
                            <td data-label="Needs" class="rg-code">@if (preg_match('/permission "([a-z.]+)"/', $op['description'] ?? '', $m) || preg_match('/Needs "([a-z.]+)"/', $op['description'] ?? '', $m)){{ $m[1] }}@else any valid token @endif</td>
                        </tr>
                    @endforeach
                @endforeach
            </x-ds.table>
        </x-ds.panel>

        <x-ds.panel title="Tokens">
            @if ($tokens->isEmpty())
                <p class="ds-muted">{{ $manage ? 'Nobody has a live token in this organisation.' : 'You have no live token.' }}</p>
            @else
                <x-ds.table caption="Live tokens">
                    <x-slot:head><tr><th scope="col">Name</th>@if ($manage)<th scope="col">Owner</th>@endif<th scope="col">May</th><th scope="col">Last used</th><th scope="col">Ends</th><th scope="col"><span class="ds-sr-only">Revoke</span></th></tr></x-slot:head>
                    @foreach ($tokens as $t)
                        <tr>
                            <td data-label="Name">{{ $t->name }}</td>
                            @if ($manage)<td data-label="Owner">{{ $t->tokenable?->name }}</td>@endif
                            <td data-label="May" class="rg-code">{{ implode(', ', $t->abilities ?? []) }}</td>
                            <td data-label="Last used">{{ $t->last_used_at?->setTimezone(config('app.timezone'))->format('j M Y, H:i') ?? 'Never' }}</td>
                            <td data-label="Ends">{{ $t->expires_at?->setTimezone(config('app.timezone'))->format('j M Y') }}</td>
                            <td><form method="POST" action="{{ route('integrations.tokens.destroy', $t->id) }}">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="trash" aria-label="Revoke {{ $t->name }}">Revoke</x-ds.button></form></td>
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </x-ds.panel>

        @if ($canMake)
            <x-ds.panel title="Make a token">
                <form method="POST" action="{{ route('integrations.tokens.store') }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Name" name="name" id="token-name" required maxlength="80" hint="What it is for, such as “Finance system sync”." />
                    <fieldset>
                        <legend>What it may do</legend>
                        @foreach ($choices as $value => $label)
                            <x-ds.checkbox name="permissions[]" :value="$value" :id="'perm-'.str_replace('.', '-', $value)" :label="$label" :hint="$value" :checked="in_array($value, (array) old('permissions', []), true)" />
                        @endforeach
                    </fieldset>
                    <x-ds.input label="Lasts (days)" name="days" id="token-days" type="number" required min="1" :max="$maxDays" :value="old('days', $defaultDays)" hint="Up to {{ $maxDays }}. A short life is safer." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Make the token</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
