<x-account-layout>
    <x-slot:title>Security</x-slot:title>
    <x-slot:heading>Security</x-slot:heading>
    <x-slot:lead>Refused requests, failed sign-ins and ended sessions, the people signed in now, and the settings that protect them. The log holds no passwords, tokens or addresses.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('security')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <section class="rg-section" aria-labelledby="settings">
            <h2 id="settings">Settings, as they are</h2>
            <x-ds.dl>@foreach ($settings as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</x-ds.dl>
        </section>

        <section class="rg-section" aria-labelledby="sessions">
            <h2 id="sessions">Signed in now</h2>
            @if (! $sessionsAvailable)
                <x-ds.empty-state title="Sessions are not kept in the database" icon="user">This installation stores sessions elsewhere, so they cannot be listed or ended from here.</x-ds.empty-state>
            @elseif ($sessions->isEmpty())
                <x-ds.empty-state title="Nobody is signed in" icon="user">No session has been active in the last {{ config('session.lifetime') }} minutes.</x-ds.empty-state>
            @else
                <x-ds.table caption="Active sessions">
                    <x-slot:head><tr><th scope="col">Person</th><th scope="col">Browser</th><th scope="col">Last active</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($sessions as $s)
                        <tr>
                            <td data-label="Person">{{ $s->name }}</td><td data-label="Browser">{{ $s->agent }}</td><td data-label="Last active">{{ \Carbon\CarbonImmutable::createFromTimestamp($s->last_activity)->diffForHumans() }}</td>
                            @if ($manage)<td data-label="Actions">@if ($s->current)<span class="rg-sub">This is you</span>@else<form method="POST" action="{{ route('operations.security.end', $s->id) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="trash">End it</x-ds.button></form>@endif</td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="log">
            <h2 id="log">The log</h2>
            <nav class="rg-tabs" aria-label="Which events">
                <a href="{{ route('operations.security') }}" @if ($kind === null) aria-current="page" @endif>All</a>
                @foreach (['access_denied' => 'Refused', 'sign_in_failed' => 'Failed sign-ins', 'session_ended' => 'Ended sessions'] as $k => $label)<a href="{{ route('operations.security', ['kind' => $k]) }}" @if ($kind === $k) aria-current="page" @endif>{{ $label }}</a>@endforeach
            </nav>
            @if ($events->isEmpty())
                <x-ds.empty-state title="Nothing logged" icon="shield-check">No event of this kind has been recorded.</x-ds.empty-state>
            @else
                <x-ds.table caption="Security events, newest first">
                    <x-slot:head><tr><th scope="col">When</th><th scope="col">What</th><th scope="col">Who</th><th scope="col">Detail</th></tr></x-slot:head>
                    @foreach ($events as $e)<tr><td data-label="When" class="rg-code">{{ $e->created_at->format('j M Y H:i') }}</td><td data-label="What">{{ ['access_denied' => 'Refused', 'sign_in_failed' => 'Failed sign-in', 'session_ended' => 'Session ended'][$e->kind] ?? $e->kind }}</td><td data-label="Who">{{ $e->user_id ? ($names[$e->user_id] ?? 'Former user') : 'Not known' }}</td><td data-label="Detail" class="rg-code">{{ $e->detail }}</td></tr>@endforeach
                </x-ds.table>
                <x-ds.pagination :paginator="$events" />
            @endif
        </section>
    </div>
</x-account-layout>
