<x-account-layout>
    <x-slot:title>Automation</x-slot:title>
    <x-slot:heading>Automation</x-slot:heading>
    <x-slot:lead>Routine checks the platform makes on a schedule, and the notice each one sends. Every rule is one of a fixed list: it never changes the register, approves anything or signs anything off. A rule speaks once for each day, week, month or quarter.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('automation')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        @if ($missing > 0 && $manage)
            <x-ds.panel title="Set up the rules">
                <form method="POST" action="{{ route('automation.install') }}" class="rg-form">@csrf
                    <p>{{ $missing }} of the {{ count($checks) }} rules have not been made yet. They are made switched off.</p>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Make the rules</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @foreach ($checks as $key => $check)
            @php($rule = $rules[$key] ?? null)
            @continue($rule === null)
            <x-ds.panel :title="$check['label']">
                <p>{{ $check['what'] }}</p>
                <p class="rg-sub">Checked {{ $check['every'] }}. Told: people whose role holds “{{ $check['audience']->label() }}”.
                    @if ($rule->last_run_at) Last run {{ $rule->last_run_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}.@else Not run yet.@endif
                    <x-ds.badge :tone="$rule->active ? 'pos' : 'neutral'">{{ $rule->active ? 'On' : 'Off' }}</x-ds.badge>
                    @if ($rule->failures > 0)<x-ds.badge tone="crit">{{ $rule->failures }} failed {{ \Illuminate\Support\Str::plural('run', $rule->failures) }}</x-ds.badge>@endif
                </p>
                @if ($manage)
                    <form method="POST" action="{{ route('automation.update', $rule) }}" class="rg-form">
                        @csrf @method('PUT')
                        <div class="rg-grid">
                            <x-ds.input label="Speak when at least" name="threshold" id="threshold-{{ $key }}" type="number" required min="0" :value="$rule->threshold" :error="false" hint="0 means it always speaks." />
                            @if ($check['param'])<x-ds.input :label="$check['param']['label']" name="param" id="param-{{ $key }}" type="number" required :min="$check['param']['min']" :max="$check['param']['max']" :value="$rule->param ?? $check['param']['default']" :error="false" />@endif
                        </div>
                        <div class="ds-field"><label class="ds-choice" for="active-{{ $key }}"><input type="checkbox" id="active-{{ $key }}" name="active" value="1" @checked($rule->active)><span class="ds-choice__text"><span class="ds-choice__label">Switched on</span></span></label></div>
                        <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                    </form>
                    <form method="POST" action="{{ route('automation.dry-run', $rule) }}" class="rg-form">@csrf<x-ds.button type="submit" variant="quiet" icon="eye">Try it now (nothing is sent)</x-ds.button></form>
                @endif
            </x-ds.panel>
        @endforeach

        <x-ds.panel title="What the rules did">
            @if ($runs->isEmpty())
                <p class="ds-muted">No rule has run yet.</p>
            @else
                <x-ds.table caption="Recent automation runs, newest first">
                    <x-slot:head><tr><th scope="col">When</th><th scope="col">Rule</th><th scope="col">Result</th><th scope="col" class="is-num">Found</th><th scope="col" class="is-num">Told</th></tr></x-slot:head>
                    @foreach ($runs as $r)
                        <tr>
                            <td data-label="When" class="rg-code">{{ $r->started_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}</td>
                            <td data-label="Rule">{{ $labels[$r->check_key] ?? $r->check_key }}@if ($r->dry_run) <x-ds.badge tone="neutral">Dry run</x-ds.badge>@endif</td>
                            <td data-label="Result"><x-ds.badge :tone="in_array($r->status, ['failed']) ? 'crit' : (in_array($r->status, ['done']) ? 'pos' : 'neutral')">{{ ucfirst($r->status) }}</x-ds.badge> <span class="rg-sub">{{ $r->summary }}</span></td>
                            <td data-label="Found" class="is-num rg-code">{{ $r->found }}</td>
                            <td data-label="Told" class="is-num rg-code">{{ $r->told }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </x-ds.panel>
    </div>
</x-account-layout>
