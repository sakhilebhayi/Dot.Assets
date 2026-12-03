@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>{{ $project->name }}</x-slot:title>
    <x-slot:heading>{{ $project->name }}</x-slot:heading>
    <x-slot:lead>{{ $project->period_start->format('j M Y') }} to {{ $project->period_end->format('j M Y') }}. {{ $project->description }}</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('verification.index')">All projects</x-ds.button>
        @if ($can['perform'])<x-ds.button icon="scan" :href="route('verification.station', $project)">Open the scan station</x-ds.button>@endif
        @if ($can['report'] && $project->status !== \App\Enums\VerificationStatus::Draft)<x-ds.button variant="quiet" icon="receipt" :href="route('verification.report', $project)">Close-out report</x-ds.button>@endif
    </x-slot:actions>

    <div class="rg-page">
        <div class="im-state" role="status">
            <x-ds.badge :tone="['draft' => 'neutral', 'active' => 'pos', 'closed' => 'ink'][$project->status->value]">{{ $project->status->label() }}</x-ds.badge>
            @if ($project->isReviewed())
                <span>Results approved {{ $project->reviewed_at->setTimezone($tz)->format('j M Y, H:i') }}.</span>
            @elseif ($project->status === \App\Enums\VerificationStatus::Closed)
                <span>Closed {{ $project->closed_at?->setTimezone($tz)->format('j M Y, H:i') }}. Decide each discrepancy, then approve the results.</span>
            @elseif ($project->status === \App\Enums\VerificationStatus::Active)
                <span>Running since {{ $project->activated_at?->setTimezone($tz)->format('j M Y, H:i') }}.</span>
            @else
                <span>A draft. Nobody can scan until it is started.</span>
            @endif
        </div>

        @foreach (['project', 'verifiers', 'review'] as $key)
            @error($key)<x-ds.alert tone="crit">{{ $message }}</x-ds.alert>@enderror
        @endforeach
        @if (session('error'))<x-ds.alert tone="crit">{{ session('error') }}</x-ds.alert>@endif

        <dl class="rg-facts" aria-label="Scope">
            <div><dt>Department</dt><dd>{{ $project->department?->name ?? 'Any' }}</dd></div>
            <div><dt>Cost centre</dt><dd>{{ $project->costCentre?->name ?? 'Any' }}</dd></div>
            <div><dt>Location</dt><dd>{{ $project->location?->path() ?? 'Anywhere' }}</dd></div>
            @if ($scopeCount !== null)<div><dt>Assets in scope</dt><dd class="is-num">{{ number_format($scopeCount) }}</dd></div>@endif
        </dl>

        @if ($project->status !== \App\Enums\VerificationStatus::Draft)
            <section class="rg-section" aria-labelledby="progress-h">
                <h2 id="progress-h">Progress</h2>
                <progress class="vf-progress" value="{{ $counts['percent'] }}" max="100" aria-label="Share of the assets in scope that have been scanned">{{ $counts['percent'] }}%</progress>
                <dl class="rg-facts">
                    <div><dt>In scope</dt><dd class="is-num">{{ number_format($counts['expected']) }}</dd></div>
                    <div><dt>Scanned</dt><dd class="is-num">{{ $counts['percent'] }}%</dd></div>
                    <div><dt>Present</dt><dd class="is-num">{{ number_format($counts['verified']) }}</dd></div>
                    <div><dt>Not found</dt><dd class="is-num">{{ number_format($counts['not_found']) }}</dd></div>
                    <div><dt>Not in the register</dt><dd class="is-num">{{ number_format($counts['unregistered']) }}</dd></div>
                    <div><dt>Never scanned</dt><dd class="is-num">{{ number_format($counts['not_scanned']) }}</dd></div>
                    <div><dt>Found elsewhere</dt><dd class="is-num">{{ number_format($counts['moved']) }}</dd></div>
                    <div><dt>Open discrepancies</dt><dd class="is-num">{{ number_format($counts['discrepancies']['open']) }}</dd></div>
                </dl>
            </section>
        @endif

        @if ($can['update'] && $project->status !== \App\Enums\VerificationStatus::Closed)
            <section class="rg-section" aria-labelledby="actions-h">
                <h2 id="actions-h">{{ $project->status === \App\Enums\VerificationStatus::Draft ? 'Get it ready' : 'Run it' }}</h2>
                <div class="rg-actions">
                    @if ($project->status === \App\Enums\VerificationStatus::Draft)
                        <x-ds.button variant="quiet" icon="edit" :href="route('verification.edit', $project)">Change scope or dates</x-ds.button>
                        <form method="POST" action="{{ route('verification.activate', $project) }}">@csrf<x-ds.button type="submit" icon="check">Start the project</x-ds.button></form>
                    @else
                        <form method="POST" action="{{ route('verification.close', $project) }}">@csrf<x-ds.button type="submit" variant="danger" icon="lock">Close the project</x-ds.button></form>
                        <p class="ds-muted">Closing is final. Nobody can scan afterwards, and every asset nobody scanned becomes a discrepancy.</p>
                    @endif
                </div>
            </section>
        @endif

        <section class="rg-section" aria-labelledby="verifiers-h">
            <h2 id="verifiers-h">Verifiers</h2>
            @if ($can['update'] && $project->status !== \App\Enums\VerificationStatus::Closed)
                @if ($eligible->isEmpty())
                    <x-ds.alert tone="cau">Nobody here has a role that allows scanning yet. Give someone the Verification Officer role under Access, then come back.</x-ds.alert>
                @else
                    <form method="POST" action="{{ route('verification.verifiers', $project) }}" class="rg-form">
                        @csrf
                        <fieldset>
                            <legend class="ds-visually-hidden">Who verifies</legend>
                            <div class="rg-grid">
                                @foreach ($eligible as $person)
                                    <x-ds.checkbox name="verifiers[]" :value="$person->id" :id="'verifier-'.$person->id" :label="$person->name" :hint="$person->email" :checked="$project->verifiers->contains('id', $person->id)" />
                                @endforeach
                            </div>
                        </fieldset>
                        <div class="rg-actions"><x-ds.button type="submit" variant="quiet" icon="check">Save verifiers</x-ds.button></div>
                    </form>
                @endif
            @elseif ($project->verifiers->isEmpty())
                <p class="ds-muted">Nobody was named.</p>
            @else
                <ul class="rg-roles">@foreach ($project->verifiers as $v)<li>{{ $v->name }}</li>@endforeach</ul>
            @endif
        </section>

        @if ($project->status !== \App\Enums\VerificationStatus::Draft)
            <section class="rg-section" aria-labelledby="disc-h">
                <div class="rg-section__head">
                    <h2 id="disc-h">Discrepancies</h2>
                    <form method="GET" action="{{ route('verification.show', $project) }}" class="rg-filters__row">
                        <x-ds.select label="Kind" name="type" placeholder="All kinds" :options="collect($types)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" :selected="$type?->value" />
                        <x-ds.select label="State" name="state" placeholder="All" :options="collect($states)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :selected="$state?->value" />
                        <x-ds.button type="submit" variant="quiet" size="sm" icon="filter">Filter</x-ds.button>
                    </form>
                </div>
                @if ($discrepancies->isEmpty())
                    <x-ds.empty-state title="Nothing disagrees with the register" icon="check-circle">{{ $type || $state ? 'Nothing matches this filter.' : 'Every scan so far matches what the register says.' }}</x-ds.empty-state>
                @else
                    <ul class="vf-list">
                        @foreach ($discrepancies as $d)
                            @include('verification.partials.discrepancy', ['d' => $d, 'names' => $names, 'canDecide' => $can['review'] && ! $project->isReviewed()])
                        @endforeach
                    </ul>
                    <x-ds.pagination :paginator="$discrepancies" />
                @endif
            </section>
        @endif

        @if ($project->status === \App\Enums\VerificationStatus::Closed && ! $project->isReviewed() && $can['review'])
            <section class="rg-section" aria-labelledby="review-h">
                <h2 id="review-h">Approve the results</h2>
                <p class="ds-muted">Possible once every discrepancy is decided, and only for someone who did not start, close or scan in this project.</p>
                <form method="POST" action="{{ route('verification.review', $project) }}" class="rg-form">
                    @csrf
                    <x-ds.textarea label="Note (optional)" name="note" rows="2" maxlength="500" />
                    <div class="rg-actions"><x-ds.button type="submit" icon="check-circle">Approve the results</x-ds.button></div>
                </form>
            </section>
        @endif

        <section class="rg-section" aria-labelledby="scans-h">
            <h2 id="scans-h">{{ $can['report'] ? 'Latest scans' : 'Your latest scans' }}</h2>
            @if ($recentScans->isEmpty())
                <p class="ds-muted">No scans yet.</p>
            @else
                <x-ds.table caption="Latest scans">
                    <x-slot:head><tr><th scope="col">Asset</th><th scope="col">Result</th><th scope="col">By</th><th scope="col">When</th></tr></x-slot:head>
                    @foreach ($recentScans as $r)
                        <tr>
                            <td data-label="Asset">{{ $r->asset?->asset_number ?? $r->scanned_code }}<span class="rg-sub">{{ $r->asset?->description ?? 'Not in the register' }}</span></td>
                            <td data-label="Result">{{ $r->outcome->label() }}</td>
                            <td data-label="By">{{ $r->verifier?->name }}</td>
                            <td data-label="When"><time datetime="{{ $r->verified_at->toIso8601String() }}">{{ $r->verified_at->setTimezone($tz)->format('j M, H:i') }}</time></td>
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>
    </div>
</x-account-layout>
