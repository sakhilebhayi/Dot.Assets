<x-account-layout>
    <x-slot:title>Integrations</x-slot:title>
    <x-slot:heading>Integrations</x-slot:heading>
    <x-slot:lead>How other systems talk to Dot.Assets and how Dot.Assets talks to them: the API, webhooks, scheduled import files, e-mail and text messages. Nothing here changes the register by itself: the API goes through the same approvals as the screens, and a fetched import file still has to be submitted by one person and approved by another.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif

        <x-ds.panel title="The API">
            <p>Version 1, with its own documentation. {{ $tokenCount }} live {{ \Illuminate\Support\Str::plural('token', $tokenCount) }}, {{ $requests }} {{ \Illuminate\Support\Str::plural('request', $requests) }} in the last day.</p>
            <p><a href="{{ route('integrations.api') }}">Open the API documentation and tokens</a></p>
        </x-ds.panel>

        <x-ds.panel title="Webhooks">
            @if ($webhooks->isEmpty())
                <p class="ds-muted">No webhook is set up. A webhook tells another system the moment something happens, such as an asset being registered or a call escalated.</p>
            @else
                <ul class="rg-history">
                    @foreach ($webhooks as $w)<li><a href="{{ route('webhooks.show', $w) }}">{{ $w->name }}</a> <x-ds.badge :tone="$w->active ? 'pos' : ($w->disabled_reason ? 'crit' : 'neutral')">{{ $w->active ? 'On' : ($w->disabled_reason ? 'Switched off by failures' : 'Off') }}</x-ds.badge><span class="rg-sub">{{ count($w->events) }} {{ \Illuminate\Support\Str::plural('event', count($w->events)) }}, to {{ parse_url($w->url, PHP_URL_HOST) }}</span></li>@endforeach
                </ul>
            @endif
            <p><a href="{{ route('webhooks.index') }}">{{ $manage ? 'Set up and manage webhooks' : 'See the webhooks' }}</a></p>
        </x-ds.panel>

        <x-ds.panel title="Scheduled imports">
            @if ($sources->isEmpty())
                <p class="ds-muted">No source is set up. A source fetches one file from an SFTP server or an https export on a schedule and hands it to the Imports page.</p>
            @else
                <ul class="rg-history">
                    @foreach ($sources as $s)<li><a href="{{ route('sources.show', $s) }}">{{ $s->name }}</a> <x-ds.badge :tone="$s->active ? 'pos' : 'neutral'">{{ $s->active ? 'On' : 'Off' }}</x-ds.badge>@if ($s->last_status === 'failed') <x-ds.badge tone="crit">Last fetch failed</x-ds.badge>@endif<span class="rg-sub">{{ strtoupper($s->driver) }}, {{ \App\Services\Integrations\ImportSources::FREQUENCIES[$s->frequency] ?? $s->frequency }}</span></li>@endforeach
                </ul>
            @endif
            <p><a href="{{ route('sources.index') }}">{{ $manage ? 'Set up and manage import sources' : 'See the import sources' }}</a></p>
            @unless ($sftpInstalled)<p class="rg-sub">No SFTP client is installed on this host, so an SFTP source cannot be switched on yet. An https export can.</p>@endunless
        </x-ds.panel>

        <x-ds.panel title="E-mail and text messages">
            <p>E-mail is on: it is set up on the host and each person chooses what they get on <a href="{{ route('account.notifications') }}">their notices page</a>.</p>
            <p>Text messages are {{ $sms ? 'on (driver: '.$smsDriver.')' : 'off: no SMS provider has been chosen yet' }}. @if ($sms)Only urgent notices are texted, and only to people who confirmed their own number and asked for it.@endif</p>
        </x-ds.panel>
    </div>
</x-account-layout>
