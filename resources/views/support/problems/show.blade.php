@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>{{ $problem->reference }}</x-slot:title>
    <x-slot:heading>{{ $problem->reference }}</x-slot:heading>
    <x-slot:lead>{{ $problem->title }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('problems.index')">Back to the problems</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('problem')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('reference')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $problem->status->isOpen() ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $problem->status->label() }}.@if ($problem->owner) Owned by {{ $problem->owner->name }}.@endif</span>
        </div>

        <dl class="rg-facts">
            <div><dt>What keeps going wrong</dt><dd>{{ $problem->statement }}</dd></div>
            <div><dt>Raised by</dt><dd>{{ $problem->creator?->name }}, {{ $problem->created_at->setTimezone($tz)->format('j M Y') }}</dd></div>
        </dl>

        @if ($manage)
            <form method="POST" action="{{ route('problems.update', $problem) }}" class="rg-form">
                @csrf @method('PUT')
                <x-ds.textarea label="Impact" name="impact" rows="2" :value="old('impact', $problem->impact)" maxlength="2000" />
                <x-ds.textarea label="Root cause" name="root_cause" rows="3" :value="old('root_cause', $problem->root_cause)" maxlength="5000" hint="Needed before it can become a known error." />
                <x-ds.textarea label="Workaround" name="workaround" rows="3" :value="old('workaround', $problem->workaround)" maxlength="5000" hint="Shown on every call linked to a known error. Needed before it can become one." />
                <x-ds.textarea label="Permanent fix" name="permanent_fix" rows="3" :value="old('permanent_fix', $problem->permanent_fix)" maxlength="5000" />
                <x-ds.textarea label="Resolution" name="resolution" rows="3" :value="old('resolution', $problem->resolution)" maxlength="5000" hint="The permanent fix and the resolution are needed to resolve it." />
                <x-ds.textarea label="What will stop it happening again" name="preventative_action" rows="3" :value="old('preventative_action', $problem->preventative_action)" maxlength="5000" hint="Needed to close it." />
                <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
            </form>
        @else
            <dl class="rg-facts">
                @foreach (['impact' => 'Impact', 'root_cause' => 'Root cause', 'workaround' => 'Workaround', 'permanent_fix' => 'Permanent fix', 'resolution' => 'Resolution', 'preventative_action' => 'Prevention'] as $col => $label)@if ($problem->{$col})<div><dt>{{ $label }}</dt><dd>{{ $problem->{$col} }}</dd></div>@endif @endforeach
            </dl>
        @endif

        @if ($next !== [])
            <x-ds.panel title="Change the state">
                <form method="POST" action="{{ route('problems.status', $problem) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Move to" name="status" :options="collect($next)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" />
                        <x-ds.button type="submit" icon="check">Change</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @endif

        @if ($owners->isNotEmpty() && $manage)
            <x-ds.panel title="Owner">
                <form method="POST" action="{{ route('problems.owner', $problem) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Owner" name="owner_id" :options="$owners->mapWithKeys(fn ($u) => [$u->id => $u->name])->all()" :selected="$problem->owner_id" />
                        <x-ds.button type="submit" variant="quiet" icon="user">Change</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="calls">
            <h2 id="calls">Incident calls it explains</h2>
            @if ($calls->isEmpty())<p class="ds-muted">No call is linked yet.</p>
            @else
                <x-ds.table caption="Calls linked to {{ $problem->reference }}">
                    <x-slot:head><tr><th scope="col">Call</th><th scope="col">State</th><th scope="col">Logged by</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($calls as $c)
                        <tr>
                            <td data-label="Call"><a href="{{ route('support.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                            <td data-label="State">{{ $c->status->label() }}</td>
                            <td data-label="Logged by">{{ $c->requester?->name }}</td>
                            @if ($manage)<td data-label="Actions"><form method="POST" action="{{ route('problems.unlink', [$problem, $c]) }}">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="x-circle">Remove</x-ds.button></form></td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
            @if ($manage)
                <form method="POST" action="{{ route('problems.link', $problem) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.input label="Link an incident call" name="reference" required maxlength="20" hint="A reference such as CALL-000012." />
                        <x-ds.button type="submit" variant="quiet" icon="plus">Link it</x-ds.button>
                    </div>
                </form>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="history">
            <h2 id="history">History</h2>
            <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('problem.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>@endforeach</ol>
        </section>
        <x-documents-panel :subject="$problem" />
    </div>
</x-account-layout>
