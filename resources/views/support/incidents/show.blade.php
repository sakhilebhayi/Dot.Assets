@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>{{ $incident->reference }}</x-slot:title>
    <x-slot:heading>{{ $incident->reference }}</x-slot:heading>
    <x-slot:lead>{{ $incident->title }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('incidents.index')">Back to the incidents</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('incident')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('reference')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $incident->status->isOpen() ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $incident->status->label() }}, severity {{ $incident->severity }}.@if ($incident->status === \App\Enums\IncidentStatus::Resolved && ! $incident->review_completed_at) The post-incident review is not written yet.@endif</span>
        </div>

        <dl class="rg-facts">
            <div><dt>Declared by</dt><dd>{{ $incident->declarer?->name }}, {{ $incident->declared_at->setTimezone($tz)->format('j M Y, H:i') }}</dd></div>
            @if ($incident->summary)<div><dt>What is known</dt><dd>{{ $incident->summary }}</dd></div>@endif
            @if ($incident->impact)<div><dt>Who is affected</dt><dd>{{ $incident->impact }}</dd></div>@endif
            @foreach (['mitigated_at' => 'Mitigated', 'resolved_at' => 'Resolved', 'closed_at' => 'Closed'] as $col => $label)@if ($incident->{$col})<div><dt>{{ $label }}</dt><dd class="is-num">{{ $incident->{$col}->setTimezone($tz)->format('j M Y, H:i') }}</dd></div>@endif @endforeach
        </dl>

        @if ($manage && $next !== [])
            <x-ds.panel title="Change the state">
                <form method="POST" action="{{ route('incidents.status', $incident) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Move to" name="status" :options="collect($next)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" />
                        <x-ds.input label="Note" name="note" maxlength="1000" />
                        <x-ds.button type="submit" icon="check">Change</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="calls">
            <h2 id="calls">Calls about it</h2>
            @if ($calls->isEmpty())<p class="ds-muted">No call is linked yet.</p>
            @else
                <x-ds.table caption="Calls linked to {{ $incident->reference }}">
                    <x-slot:head><tr><th scope="col">Call</th><th scope="col">State</th><th scope="col">With</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($calls as $c)
                        <tr>
                            <td data-label="Call"><a href="{{ route('support.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                            <td data-label="State">{{ $c->status->label() }}</td>
                            <td data-label="With">{{ $c->assignee?->name ?? 'Nobody yet' }}</td>
                            @if ($manage)<td data-label="Actions"><form method="POST" action="{{ route('incidents.unlink', [$incident, $c]) }}">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="x-circle">Remove</x-ds.button></form></td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
            @if ($manage && $incident->status->isOpen())
                <form method="POST" action="{{ route('incidents.link', $incident) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.input label="Link a call" name="reference" required maxlength="20" hint="{{ $candidates->isEmpty() ? 'A reference such as CALL-000012.' : 'For example '.$candidates->first()->reference.'. Incident calls only.' }}" />
                        <x-ds.button type="submit" variant="quiet" icon="plus">Link it</x-ds.button>
                    </div>
                </form>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="log">
            <h2 id="log">Communication log</h2>
            @if ($updates->isEmpty())<p class="ds-muted">Nothing has been logged yet.</p>
            @else
                <ol class="sp-thread">
                    @foreach ($updates as $u)
                        <li data-internal="{{ $u->audience === 'internal' ? 'true' : 'false' }}">
                            <div class="sp-thread__head"><span class="sp-thread__who">{{ $u->author?->name }}</span><span class="sp-thread__when">{{ $u->created_at->setTimezone($tz)->format('j M Y, H:i') }}</span><x-ds.badge :tone="$u->audience === 'internal' ? 'neutral' : 'info'">{{ $u->audience === 'internal' ? 'To the team' : 'To the people affected' }}</x-ds.badge></div>
                            <p class="sp-thread__body">{{ $u->body }}</p>
                        </li>
                    @endforeach
                </ol>
            @endif
            @if ($manage)
                <form method="POST" action="{{ route('incidents.updates.store', $incident) }}" class="rg-form">
                    @csrf
                    <x-ds.select label="Who is it for" name="audience" :options="['internal' => 'The support team', 'stakeholders' => 'The people affected']" />
                    <x-ds.textarea label="Update" name="body" rows="3" required maxlength="5000" hint="Record what was said or sent. This log does not send anything by itself." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="message">Add to the log</x-ds.button></div>
                </form>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="review">
            <h2 id="review">Post-incident review</h2>
            @if ($incident->review_completed_at)
                <dl class="rg-facts">
                    <div><dt>Summary</dt><dd>{{ $incident->review_summary }}</dd></div>
                    <div><dt>Cause</dt><dd>{{ $incident->review_cause }}</dd></div>
                    @if ($incident->review_went_well)<div><dt>What went well</dt><dd>{{ $incident->review_went_well }}</dd></div>@endif
                    <div><dt>What will improve</dt><dd>{{ $incident->review_improvements }}</dd></div>
                </dl>
            @elseif ($manage && in_array($incident->status, [\App\Enums\IncidentStatus::Resolved, \App\Enums\IncidentStatus::Closed], true))
                <form method="POST" action="{{ route('incidents.review', $incident) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="What happened" name="summary" rows="3" required maxlength="5000" />
                    <x-ds.textarea label="Why it happened" name="cause" rows="3" required maxlength="5000" />
                    <x-ds.textarea label="What went well" name="went_well" rows="2" maxlength="5000" />
                    <x-ds.textarea label="What will be improved" name="improvements" rows="3" required maxlength="5000" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Record the review</x-ds.button></div>
                </form>
            @else
                <p class="ds-muted">The review is written once the incident is resolved. It has to be recorded before the incident can be closed.</p>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="history">
            <h2 id="history">History</h2>
            <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('incident.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>@endforeach</ol>
        </section>
        <x-documents-panel :subject="$incident" />
    </div>
</x-account-layout>
