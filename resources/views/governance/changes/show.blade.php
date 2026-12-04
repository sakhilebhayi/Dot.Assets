@php
    $when = fn ($d) => $d ? $d->setTimezone($tz)->format('j M Y, H:i') : null;
    $tone = match ($change->status->value) { 'approved', 'closed', 'reviewed', 'implemented' => 'clear', 'rejected', 'cancelled' => 'alert', default => 'attention' };
    $status = $change->status;
@endphp
<x-account-layout>
    <x-slot:title>{{ $change->reference }}</x-slot:title>
    <x-slot:heading>{{ $change->reference }}</x-slot:heading>
    <x-slot:lead>{{ $change->title }}</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('changes.index')">Back to the changes</x-ds.button>
        @if ($author && $status->value === 'draft')<x-ds.button variant="quiet" icon="edit" :href="route('changes.edit', $change)">Edit</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $tone }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $status->label() }}. {{ $change->type->label() }} change, asked by {{ $change->requester?->name }}.@if ($status->value === 'submitted') {{ $decisions->where('decision', 'approved')->count() }} of {{ $change->approvals_required }} approvals given.@endif</span>
        </div>

        <dl class="rg-facts">
            <div><dt>Risk</dt><dd>{{ $levels[$change->risk] ?? '' }}</dd></div>
            <div><dt>Impact</dt><dd>{{ $levels[$change->impact] ?? '' }}</dd></div>
            <div><dt>Window</dt><dd class="is-num">@if ($change->window_start){{ $when($change->window_start) }} to {{ $when($change->window_end) }}@else Not set @endif</dd></div>
            <div><dt>Carried out by</dt><dd>{{ $change->implementer?->name ?? 'Nobody yet' }}</dd></div>
            @if ($change->release)<div><dt>Release</dt><dd><a href="{{ route('releases.show', $change->release) }}">{{ $change->release->reference }}</a> {{ $change->release->name }}</dd></div>@endif
            @if ($change->outcome)<div><dt>Outcome</dt><dd>{{ $change->outcome->label() }}</dd></div>@endif
        </dl>

        <section class="rg-section" aria-labelledby="what">
            <h2 id="what">What will change</h2>
            <p class="sp-thread__body">{{ $change->description }}</p>
            <dl class="rg-facts">
                @foreach (['risk_assessment' => 'Risk assessment', 'impact_assessment' => 'Impact assessment', 'backout_plan' => 'How to undo it', 'test_plan' => 'How it is tested', 'review_notes' => 'Review'] as $col => $label)
                    @if ($change->{$col})<div><dt>{{ $label }}</dt><dd>{{ $change->{$col} }}@if ($col === 'review_notes' && $change->reviewer)<span class="rg-sub">{{ $change->reviewer->name }}, {{ $when($change->reviewed_at) }}</span>@endif</dd></div>@endif
                @endforeach
            </dl>
        </section>

        @if ($conflicts->isNotEmpty())
            <x-ds.alert tone="cau" title="Overlaps another change">
                In this window, on the same assets:
                @foreach ($conflicts as $other)<a href="{{ route('changes.show', $other) }}">{{ $other->reference }}</a> ({{ $other->title }}, {{ $when($other->window_start) }} to {{ $when($other->window_end) }})@if (! $loop->last), @endif @endforeach.
                @if ($change->type->value !== 'emergency') It cannot be scheduled until one of them moves.@endif
            </x-ds.alert>
        @endif

        <section class="rg-section" aria-labelledby="links">
            <h2 id="links">What it touches</h2>
            <dl class="rg-facts">
                <div><dt>Assets</dt><dd>@forelse ($assets as $a)<a href="{{ route('assets.show', $a) }}">{{ $a->asset_number }}</a>@if (! $loop->last), @endif @empty None @endforelse</dd></div>
                <div><dt>Calls</dt><dd>@forelse ($calls as $c)<a href="{{ route('support.show', $c) }}">{{ $c->reference }}</a>@if (! $loop->last), @endif @empty None @endforelse</dd></div>
                <div><dt>Problems</dt><dd>@forelse ($problems as $p)<a href="{{ route('problems.show', $p) }}">{{ $p->reference }}</a>@if (! $loop->last), @endif @empty None @endforelse</dd></div>
            </dl>
        </section>

        <section class="rg-section" aria-labelledby="decisions">
            <h2 id="decisions">Decisions</h2>
            @if ($decisions->isEmpty())
                <p class="ds-muted">@if ($status->value === 'draft') Not submitted yet. @elseif ($change->approvals_required === 0) A standard change is approved when it is submitted. @else Nobody has decided yet. @endif</p>
                @if ($approvers->isNotEmpty() && $status->value === 'submitted')<p class="ds-muted">Asked to decide: {{ $approvers->pluck('name')->implode(', ') }}.</p>@endif
            @else
                <ol class="rc-history">@foreach ($decisions as $d)<li><span class="rg-code">{{ $when($d->decided_at) }}</span> {{ $d->approver?->name }} {{ $d->decision }}@if ($d->comment): {{ $d->comment }}@endif</li>@endforeach</ol>
            @endif

            @if ($decide)
                <form method="POST" action="{{ route('changes.decide', $change) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="Your comment" name="comment" rows="2" maxlength="2000" hint="Needed when you reject." />
                    <div class="sp-inline">
                        <x-ds.button type="submit" name="decision" value="approve" icon="check">Approve</x-ds.button>
                        <x-ds.button type="submit" name="decision" value="reject" variant="danger" icon="x-circle">Reject</x-ds.button>
                    </div>
                </form>
            @endif
        </section>

        @if ($author || $implement)
            <x-ds.panel title="Next step">
                <div class="sp-inline">
                    @if ($author && $status->value === 'draft')<form method="POST" action="{{ route('changes.submit', $change) }}">@csrf<x-ds.button type="submit" icon="check">Submit for a decision</x-ds.button></form>@endif
                    @if ($author && $status->value === 'submitted')<form method="POST" action="{{ route('changes.withdraw', $change) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="undo">Take it back to a draft</x-ds.button></form>@endif
                    @if ($author && $status->value === 'rejected')<form method="POST" action="{{ route('changes.rework', $change) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="edit">Rework it</x-ds.button></form>@endif
                    @if ($implement && $status->value === 'scheduled')<form method="POST" action="{{ route('changes.start', $change) }}">@csrf<x-ds.button type="submit" icon="arrow-right">Start carrying it out</x-ds.button></form>@endif
                    @if ($implement && $status->value === 'scheduled')<form method="POST" action="{{ route('changes.unschedule', $change) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="undo">Take it off the schedule</x-ds.button></form>@endif
                    @if ($implement && $status->value === 'in_progress')<form method="POST" action="{{ route('changes.implemented', $change) }}">@csrf<x-ds.button type="submit" icon="check">It has been carried out</x-ds.button></form>@endif
                    @if ($implement && $status->value === 'reviewed')<form method="POST" action="{{ route('changes.close', $change) }}">@csrf<x-ds.button type="submit" icon="check">Close it</x-ds.button></form>@endif
                </div>

                @if ($implement && $status->value === 'approved')
                    <form method="POST" action="{{ route('changes.schedule', $change) }}" class="rg-form">
                        @csrf
                        <div class="rg-grid">
                            <x-ds.input label="Window starts" name="window_start" type="datetime-local" :value="old('window_start', $change->window_start?->setTimezone($tz)->format('Y-m-d\TH:i'))" id="sched-start" />
                            <x-ds.input label="Window ends" name="window_end" type="datetime-local" :value="old('window_end', $change->window_end?->setTimezone($tz)->format('Y-m-d\TH:i'))" id="sched-end" hint="In {{ $tz }} time." />
                        </div>
                        <div class="rg-form__buttons"><x-ds.button type="submit" icon="calendar">Schedule it</x-ds.button></div>
                    </form>
                @endif

                @if ($implement && $status->value === 'implemented')
                    <form method="POST" action="{{ route('changes.review', $change) }}" class="rg-form">
                        @csrf
                        <x-ds.select label="How did it turn out?" name="outcome" :options="collect($outcomes)->mapWithKeys(fn ($o) => [$o->value => $o->label()])->all()" />
                        <x-ds.textarea label="Review" name="notes" rows="3" required maxlength="5000" hint="What went well, what did not, and what to do differently." />
                        <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Record the review</x-ds.button></div>
                    </form>
                @endif

                @if ($author && in_array($status->value, ['draft', 'submitted', 'approved', 'scheduled'], true))
                    <form method="POST" action="{{ route('changes.cancel', $change) }}" class="rg-form">
                        @csrf
                        <div class="sp-inline">
                            <x-ds.input label="Why cancel it" name="reason" maxlength="1000" id="cancel-reason" />
                            <x-ds.button type="submit" variant="danger" icon="x-circle">Cancel the change</x-ds.button>
                        </div>
                    </form>
                @endif
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="history">
            <h2 id="history">History</h2>
            <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('change.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>@endforeach</ol>
        </section>
        <x-documents-panel :subject="$change" />
    </div>
</x-account-layout>
