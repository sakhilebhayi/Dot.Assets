@php
    $when = fn ($d) => $d ? $d->setTimezone($tz)->format('j M Y, H:i') : null;
    $sev = [1 => 'Critical', 2 => 'High', 3 => 'Medium', 4 => 'Low'];
    $status = $release->status;
    $tone = $status->value === 'deployed' ? 'clear' : ($status->value === 'cancelled' ? 'alert' : 'attention');
@endphp
<x-account-layout>
    <x-slot:title>{{ $release->reference }}</x-slot:title>
    <x-slot:heading>{{ $release->reference }}</x-slot:heading>
    <x-slot:lead>{{ $release->name }}@if ($release->version) {{ $release->version }}@endif</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('releases.index')">Back to the releases</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $tone }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $status->label() }}. Managed by {{ $release->manager?->name }}.</span>
        </div>

        <dl class="rg-facts">
            <div><dt>Planned for</dt><dd class="is-num">{{ $release->planned_on?->format('j M Y') ?? 'Not set' }}</dd></div>
            <div><dt>Tests passed</dt><dd class="is-num">{{ $gate['passed'] }} of {{ $gate['cases'] }}@if ($gate['percent'] !== null) ({{ $gate['percent'] }}%, {{ $gate['threshold'] }}% needed)@endif</dd></div>
            <div><dt>Testing signed off by</dt><dd>@if ($release->uatSigner){{ $release->uatSigner->name }}, {{ $when($release->uat_signed_off_at) }}@else Not yet @endif</dd></div>
            <div><dt>Deployment approved by</dt><dd>@if ($release->deploymentApprover){{ $release->deploymentApprover->name }}, {{ $when($release->deployment_approved_at) }}@else Not yet @endif</dd></div>
            @if ($release->deployed_at)<div><dt>Deployed</dt><dd class="is-num">{{ $when($release->deployed_at) }}</dd></div>@endif
        </dl>
        @if ($release->description)<p class="sp-thread__body">{{ $release->description }}</p>@endif

        @if ($status->isOpen())
            <section class="rg-section" aria-labelledby="gate">
                <h2 id="gate">Can it go live?</h2>
                @if ($gate['met'])
                    <x-ds.alert tone="pos">Every condition is met.</x-ds.alert>
                @else
                    <x-ds.alert tone="cau" title="Not yet"><ul>@foreach ($gate['unmet'] as $line)<li>{{ $line }}</li>@endforeach</ul></x-ds.alert>
                @endif
            </section>
        @endif

        <section class="rg-section" aria-labelledby="changes">
            <h2 id="changes">Changes in this release</h2>
            @if ($changes->isEmpty())<p class="ds-muted">No change is in this release yet.</p>
            @else
                <x-ds.table caption="Changes in {{ $release->reference }}">
                    <x-slot:head><tr><th scope="col">Change</th><th scope="col">State</th><th scope="col">Asked by</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($changes as $c)
                        <tr>
                            <td data-label="Change"><a href="{{ route('changes.show', $c) }}">{{ $c->reference }}</a><span class="rg-sub">{{ $c->title }}</span></td>
                            <td data-label="State">{{ $c->status->label() }}</td>
                            <td data-label="Asked by">{{ $c->requester?->name }}</td>
                            @if ($manage)<td data-label="Actions"><form method="POST" action="{{ route('releases.detach', [$release, $c]) }}">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="x-circle">Take out</x-ds.button></form></td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
            @if ($manage && $available->isNotEmpty())
                <form method="POST" action="{{ route('releases.attach', $release) }}" class="rg-form">
                    @csrf
                    <div class="sp-inline">
                        <x-ds.select label="Add a change" name="change" :options="$available->mapWithKeys(fn ($c) => [$c->id => $c->reference.' '.$c->title.' ('.$c->status->label().')'])->all()" placeholder="Choose a change" id="attach-change" />
                        <x-ds.button type="submit" variant="quiet" icon="plus">Add it</x-ds.button>
                    </div>
                </form>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="tests">
            <h2 id="tests">User acceptance tests</h2>
            @if ($cases->isEmpty())<p class="ds-muted">No test is written yet.</p>
            @else
                <x-ds.table caption="Tests of {{ $release->reference }}">
                    <x-slot:head><tr><th scope="col" class="is-num">No.</th><th scope="col">Test</th><th scope="col">Needed</th><th scope="col">Latest result</th>@if ($test)<th scope="col">Record a result</th>@endif</tr></x-slot:head>
                    @foreach ($cases as $case)
                        @php($run = $latest->get($case->id))
                        <tr>
                            <td data-label="No." class="is-num rg-code">{{ $case->number }}</td>
                            <td data-label="Test"><strong>{{ $case->title }}</strong><span class="rg-sub">{{ $case->steps }}</span><span class="rg-sub">Expected: {{ $case->expected }}</span>@if ($case->assignee)<span class="rg-sub">For {{ $case->assignee->name }}</span>@endif</td>
                            <td data-label="Needed">{{ $case->required ? 'Required' : 'Optional' }}</td>
                            <td data-label="Latest result">@if ($run)<x-ds.badge :tone="$run->result->value === 'pass' ? 'pos' : ($run->result->value === 'fail' ? 'crit' : 'cau')">{{ $run->result->label() }}</x-ds.badge><span class="rg-sub">{{ $run->executor?->name }}, {{ $when($run->executed_at) }}</span>@if ($run->notes)<span class="rg-sub">{{ $run->notes }}</span>@endif @foreach ($documents->get($run->id, collect()) as $doc)<a href="{{ route('releases.documents.show', $doc) }}">{{ $doc->original_name }}</a> @endforeach @else Not run @endif</td>
                            @if ($test)
                                <td data-label="Record a result">
                                    <form method="POST" action="{{ route('releases.cases.run', $case) }}" enctype="multipart/form-data" class="rg-form">
                                        @csrf
                                        <x-ds.select label="Result" name="result" :options="['pass' => 'Passed', 'fail' => 'Failed', 'blocked' => 'Blocked']" :id="'result-'.$case->id" />
                                        <x-ds.input label="Notes" name="notes" maxlength="3000" :id="'notes-'.$case->id" hint="Needed when it failed." />
                                        <x-ds.input label="Evidence (PDF or picture)" name="evidence" type="file" :id="'evidence-'.$case->id" />
                                        <x-ds.button type="submit" variant="quiet" icon="check">Record</x-ds.button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
            @if ($manage)
                <form method="POST" action="{{ route('releases.cases.store', $release) }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <div class="rg-span"><x-ds.input label="Test title" name="title" maxlength="200" id="case-title" /></div>
                        <x-ds.textarea label="Steps to follow" name="steps" rows="3" maxlength="5000" id="case-steps" />
                        <x-ds.textarea label="What should happen" name="expected" rows="3" maxlength="2000" id="case-expected" />
                        <x-ds.select label="Give it to" name="assigned_to" :options="$testers->mapWithKeys(fn ($u) => [$u->id => $u->name])->all()" placeholder="Anyone who tests" id="case-assignee" />
                        <x-ds.checkbox label="This test must pass" name="required" value="1" id="case-required" :checked="true" />
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="plus">Add the test</x-ds.button></div>
                </form>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="defects">
            <h2 id="defects">Defects</h2>
            @if ($defects->isEmpty())<p class="ds-muted">No defect has been logged.</p>
            @else
                <x-ds.table caption="Defects of {{ $release->reference }}">
                    <x-slot:head><tr><th scope="col">Defect</th><th scope="col">Severity</th><th scope="col">State</th><th scope="col">Call</th>@if ($test)<th scope="col">Change the state</th>@endif</tr></x-slot:head>
                    @foreach ($defects as $defect)
                        <tr>
                            <td data-label="Defect"><strong>{{ $defect->title }}</strong>@if ($defect->description)<span class="rg-sub">{{ $defect->description }}</span>@endif<span class="rg-sub">{{ $defect->reporter?->name }}</span></td>
                            <td data-label="Severity">{{ $sev[$defect->severity] ?? $defect->severity }}</td>
                            <td data-label="State">{{ $defect->status->label() }}</td>
                            <td data-label="Call">@if ($defect->call)<a href="{{ route('support.show', $defect->call) }}">{{ $defect->call->reference }}</a>@else None @endif</td>
                            @if ($test)
                                <td data-label="Change the state">
                                    <form method="POST" action="{{ route('releases.defects.status', $defect) }}" class="sp-inline">
                                        @csrf
                                        <x-ds.select label="State" name="status" :options="collect(\App\Enums\DefectStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :selected="$defect->status->value" :id="'defect-'.$defect->id" />
                                        <x-ds.button type="submit" variant="quiet" icon="check">Change</x-ds.button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
            @if ($test)
                <form method="POST" action="{{ route('releases.defects.store', $release) }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <div class="rg-span"><x-ds.input label="What is wrong" name="title" maxlength="200" id="defect-title" /></div>
                        <x-ds.select label="Severity" name="severity" :options="$sev" :selected="3" id="defect-severity" />
                        <x-ds.input label="Call that reports it" name="call" maxlength="20" id="defect-call" hint="A reference such as CALL-000012, if there is one." />
                        <div class="rg-span"><x-ds.textarea label="Details" name="description" rows="3" maxlength="3000" id="defect-description" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="alert-triangle">Log the defect</x-ds.button></div>
                </form>
            @endif
        </section>

        @if ($status->isOpen())
            <x-ds.panel title="Move the release on">
                <div class="sp-inline">
                    @if ($manage && $status->value === 'planned')<form method="POST" action="{{ route('releases.transition', $release) }}">@csrf<input type="hidden" name="to" value="in_uat"><x-ds.button type="submit" icon="arrow-right">Start user testing</x-ds.button></form>@endif
                    @if ($manage && $status->value === 'in_uat')<form method="POST" action="{{ route('releases.transition', $release) }}">@csrf<input type="hidden" name="to" value="ready"><x-ds.button type="submit" icon="check">Testing is complete</x-ds.button></form>@endif
                    @if ($manage && in_array($status->value, ['ready', 'approved'], true))<form method="POST" action="{{ route('releases.reopen', $release) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="undo">Back to user testing</x-ds.button></form>@endif
                    @if ($canSignoff && $status->value === 'ready' && ! $release->uat_signed_off_by)<form method="POST" action="{{ route('releases.signoff', $release) }}">@csrf<x-ds.button type="submit" icon="check">Sign the testing off</x-ds.button></form>@endif
                    @if ($canDeploy && $status->value === 'ready' && $release->uat_signed_off_by)<form method="POST" action="{{ route('releases.approve', $release) }}">@csrf<x-ds.button type="submit" icon="check">Approve the deployment</x-ds.button></form>@endif
                    @if ($canDeploy && $status->value === 'approved')<form method="POST" action="{{ route('releases.deployed', $release) }}">@csrf<x-ds.button type="submit" icon="check">It has been deployed</x-ds.button></form>@endif
                    @if ($manage)<form method="POST" action="{{ route('releases.transition', $release) }}">@csrf<input type="hidden" name="to" value="cancelled"><x-ds.button type="submit" variant="danger" icon="x-circle">Cancel the release</x-ds.button></form>@endif
                </div>
            </x-ds.panel>
        @endif

        @if ($manage)
            <x-ds.panel title="Details">
                <form method="POST" action="{{ route('releases.update', $release) }}" class="rg-form">
                    @csrf @method('PUT')
                    <div class="rg-grid">
                        <x-ds.input label="Name" name="name" :value="old('name', $release->name)" required maxlength="160" id="rel-name" />
                        <x-ds.input label="Version" name="version" :value="old('version', $release->version)" maxlength="40" id="rel-version" />
                        <x-ds.input label="Planned for" name="planned_on" type="date" :value="old('planned_on', $release->planned_on?->toDateString())" id="rel-planned" />
                        <div class="rg-span"><x-ds.textarea label="What it brings" name="description" :value="old('description', $release->description)" rows="3" maxlength="5000" id="rel-description" /></div>
                        <div class="rg-span"><x-ds.textarea label="Notes" name="notes" :value="old('notes', $release->notes)" rows="2" maxlength="5000" id="rel-notes" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="history">
            <h2 id="history">History</h2>
            <ol class="rc-history">@foreach ($history as $h)<li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('release.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>@endforeach</ol>
        </section>
    </div>
</x-account-layout>
