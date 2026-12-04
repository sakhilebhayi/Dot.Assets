@php
    $tz = config('app.timezone');
    $tone = ['critical' => 'crit', 'high' => 'cau', 'medium' => 'info', 'low' => 'neutral'][$call->priority->value];
    $open = $call->status->isOpen();
    $state = $call->status === \App\Enums\SupportStatus::Resolved ? 'attention' : ($open ? 'attention' : 'clear');
@endphp
<x-account-layout>
    <x-slot:title>{{ $call->reference }}</x-slot:title>
    <x-slot:heading>{{ $call->reference }}</x-slot:heading>
    <x-slot:lead>{{ $call->title }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('support.index')">Back to the calls</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('call')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @error('body')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        @if ($knownError)
            <div class="sp-known" role="note">
                <strong>This is a known error: {{ $knownError->reference }}, {{ $knownError->title }}.</strong>
                <span>Workaround: {{ $knownError->workaround }}</span>
            </div>
        @endif

        <div class="cr-state" data-state="{{ $state }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $call->status->label() }}.
                @if ($call->status === \App\Enums\SupportStatus::Resolved){{ $isRequester ? 'Please confirm that it is fixed, or say what is still wrong.' : 'Waiting for the requester to confirm.' }}
                @elseif ($call->assigned_to === null && $open)Waiting at {{ strtolower(\App\Services\Support\SupportLines::label($call->line)) }}, not yet given to anyone.
                @elseif ($open)With {{ $call->assignee?->name }}.@endif
            </span>
        </div>

        @if ($internal)
            <div class="sp-clocks" aria-label="Service levels">
                <x-support.clock name="Response" :clock="$clocks['response']" :due="$call->response_due_at" />
                <x-support.clock name="Fix" :clock="$clocks['resolution']" :due="$call->resolution_due_at" />
                <div class="sp-clock"><span class="sp-clock__name">Service level</span><span class="sp-clock__state">{{ $call->policy?->name ?? 'None' }}</span><span class="sp-clock__note">Counted in support hours. Waiting stops the fix clock.</span></div>
            </div>
        @elseif ($call->resolution_due_at && $open)
            <p class="rg-summary">We aim to respond by {{ $call->response_due_at?->setTimezone($tz)->format('j M, H:i') }} and to fix it by {{ $call->resolution_due_at->setTimezone($tz)->format('j M, H:i') }}, counted in support hours.</p>
        @endif

        <dl class="rg-facts">
            <div><dt>Priority</dt><dd><x-ds.badge :tone="$tone">{{ $call->priority->label() }}</x-ds.badge></dd></div>
            <div><dt>Kind</dt><dd>{{ $call->kind->label() }}, {{ strtolower($call->category->label()) }}</dd></div>
            <div><dt>Logged by</dt><dd>{{ $call->requester?->name }}, {{ $call->created_at->setTimezone($tz)->format('j M Y, H:i') }}</dd></div>
            <div><dt>Support line</dt><dd>{{ \App\Services\Support\SupportLines::label($call->line) }}@if ($call->escalation_count > 0)<span class="rg-sub">Escalated {{ $call->escalation_count }} {{ \Illuminate\Support\Str::plural('time', $call->escalation_count) }}</span>@endif</dd></div>
            <div><dt>Impact and urgency</dt><dd>{{ [1 => 'Many people', 2 => 'A team', 3 => 'One person'][$call->impact] }}, {{ [1 => 'work stopped', 2 => 'work slowed', 3 => 'can wait'][$call->urgency] }}</dd></div>
            @if ($call->department)<div><dt>Department</dt><dd>{{ $call->department->name }}</dd></div>@endif
            @if ($call->location)<div><dt>Where</dt><dd>{{ $call->location->path() }}</dd></div>@endif
            @if ($call->incident && $internal)<div><dt>Major incident</dt><dd><a href="{{ route('incidents.show', $call->incident) }}">{{ $call->incident->reference }}</a></dd></div>@endif
            @if ($call->problem && $internal && Gate::allows('view', $call->problem))<div><dt>Problem</dt><dd><a href="{{ route('problems.show', $call->problem) }}">{{ $call->problem->reference }}</a></dd></div>@endif
            @if ($call->reopen_count > 0)<div><dt>Reopened</dt><dd class="is-num">{{ $call->reopen_count }}</dd></div>@endif
        </dl>

        <section class="rg-section" aria-labelledby="what">
            <h2 id="what">What was reported</h2>
            <p class="sp-thread__body">{{ $call->description }}</p>
            @if ($call->assets->isNotEmpty())
                <ul class="rg-roles">@foreach ($call->assets as $asset)<li>@can('view', $asset)<a href="{{ route('assets.show', $asset) }}">{{ $asset->asset_number }}</a>@else{{ $asset->asset_number }}@endcan <span class="rg-sub">{{ $asset->description }}</span></li>@endforeach</ul>
            @endif
        </section>

        @if ($call->resolution)
            <section class="rg-section" aria-labelledby="fix">
                <h2 id="fix">How it was fixed</h2>
                <p class="sp-thread__body">{{ $call->resolution }}</p>
                @if ($call->root_cause && $internal)<p class="sp-thread__fact">Root cause: {{ $call->root_cause }}</p>@endif
            </section>
        @endif

        @if ($can['confirm'])
            <x-ds.panel title="Is it fixed?">
                <form method="POST" action="{{ route('support.confirm', $call) }}" class="rg-form">@csrf<div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Yes, it is fixed</x-ds.button></div></form>
            </x-ds.panel>
        @endif
        @if ($can['reopen'])
            <x-ds.panel title="{{ $call->status === \App\Enums\SupportStatus::Closed ? 'It came back' : 'Not fixed' }}">
                <form method="POST" action="{{ route('support.reopen', $call) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="What is still wrong?" name="reason" id="reopen-reason" rows="3" required maxlength="1000" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="undo">Open it again</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($can['work'])
            <x-ds.panel title="Work on it">
                @if ($call->status->isPending())
                    <form method="POST" action="{{ route('support.resume', $call) }}" class="rg-form">@csrf<div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Carry on (the fix clock starts again)</x-ds.button></div></form>
                @else
                    <form method="POST" action="{{ route('support.start', $call) }}" class="rg-form">@csrf<div class="rg-form__buttons"><x-ds.button type="submit" icon="check">{{ $call->assigned_to === null ? 'Take it and start' : 'Start work' }}</x-ds.button></div></form>
                @endif
                <form method="POST" action="{{ route('support.wait', $call) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Waiting for" name="who" :options="['requester' => 'The requester', 'vendor' => 'A supplier']" />
                        <x-ds.input label="What are you waiting for?" name="note" required maxlength="1000" />
                        <x-ds.button type="submit" variant="quiet" icon="hourglass">Stop the clock and wait</x-ds.button>
                    </div>
                </form>
                <form method="POST" action="{{ route('support.resolve', $call) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="What fixed it?" name="resolution" rows="3" required maxlength="5000" />
                    <x-ds.input label="Root cause, if known" name="root_cause" maxlength="2000" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check-circle">Resolve it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($assignable->isNotEmpty())
            <x-ds.panel title="Give it to someone">
                <form method="POST" action="{{ route('support.assign', $call) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Who" name="assignee_id" :options="$assignable->mapWithKeys(fn ($u) => [$u->id => $u->name])->all()" :selected="$call->assigned_to" />
                        <x-ds.button type="submit" icon="user">Give it</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @endif

        @if ($can['escalate'])
            <x-ds.panel title="Hand it up to line {{ $call->line + 1 }}">
                <form method="POST" action="{{ route('support.escalate', $call) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="Why does it need the next line?" name="reason" id="escalate-reason" rows="2" required maxlength="1000" hint="It keeps its reference and its clock; it goes to the next line's queue." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="arrow-right">Escalate</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($can['priority'])
            <x-ds.panel title="Change the priority">
                <form method="POST" action="{{ route('support.priority', $call) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Affected" name="impact" :options="['1' => 'Many people', '2' => 'A team', '3' => 'One person']" :selected="$call->impact" />
                        <x-ds.select label="Urgency" name="urgency" :options="['1' => 'Work stopped', '2' => 'Work slowed', '3' => 'Can wait']" :selected="$call->urgency" />
                        <x-ds.input label="Why" name="reason" id="cancel-reason" required maxlength="500" />
                        <x-ds.button type="submit" variant="quiet" icon="sliders">Change</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="thread">
            <h2 id="thread">History and replies</h2>
            <ol class="sp-thread">
                @foreach ($events as $e)
                    <li data-internal="{{ $e->isInternal() ? 'true' : 'false' }}">
                        <div class="sp-thread__head">
                            <span class="sp-thread__who">{{ $e->actor?->name ?? 'The system' }}</span>
                            <span class="sp-thread__when">{{ $e->created_at->setTimezone($tz)->format('j M Y, H:i') }}</span>
                            <x-ds.badge tone="{{ $e->isInternal() ? 'cau' : 'neutral' }}">{{ $e->isInternal() ? 'Internal, the requester cannot see this' : $e->kind->label() }}</x-ds.badge>
                        </div>
                        @if ($e->body)<p class="sp-thread__body">{{ $e->body }}</p>@endif
                    </li>
                @endforeach
            </ol>
        </section>

        @if ($can['reply'])
            <x-ds.panel title="Reply">
                <form method="POST" action="{{ route('support.comment', $call) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="Your reply" name="body" id="reply-body" rows="4" required maxlength="5000" hint="{{ $isRequester ? 'The desk is told.' : 'The requester is told.' }}" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="message">Send</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
        @if ($can['note'])
            <x-ds.panel title="Internal note">
                <form method="POST" action="{{ route('support.note', $call) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="A note for the support team" name="body" id="note-body" rows="3" required maxlength="5000" hint="The requester never sees this." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="edit">Add the note</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="docs">
            <h2 id="docs">Attachments</h2>
            @if ($documents->isEmpty())<p class="ds-muted">None attached.</p>
            @else<ul class="rg-roles">@foreach ($documents as $doc)<li><a href="{{ route('support.documents.show', $doc) }}">{{ $doc->original_name }}</a> <span class="rg-sub">{{ number_format($doc->size_bytes / 1024, 0) }} KB, {{ $doc->uploader?->name }}</span></li>@endforeach</ul>@endif
            @if ($can['attach'])
                <form method="POST" action="{{ route('support.attach', $call) }}" enctype="multipart/form-data" class="rg-form">
                    @csrf
                    <x-ds.input label="Attach a document or a picture" name="document" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" hint="PDF, JPEG, PNG or WebP, up to 8 MB." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="upload">Attach</x-ds.button></div>
                </form>
            @endif
        </section>

        @if ($can['cancel'])
            <x-ds.panel title="Cancel the call">
                <form method="POST" action="{{ route('support.cancel', $call) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why" name="reason" id="withdraw-reason" required maxlength="1000" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="danger" icon="ban">Cancel it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
