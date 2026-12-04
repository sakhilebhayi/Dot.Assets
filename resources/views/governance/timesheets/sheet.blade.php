@php($dur = fn (int $m) => \App\Support\SupportView::duration($m))
@php($tone = fn ($s) => match ($s->value) { 'approved' => 'pos', 'rejected' => 'crit', 'submitted' => 'info', default => 'neutral' })
@php($week = \Carbon\CarbonImmutable::parse($sheet->week_start->toDateString()))
<x-account-layout>
    <x-slot:title>Timesheet, week of {{ $week->format('j M Y') }}</x-slot:title>
    <x-slot:heading>{{ $own ? 'My timesheet' : $sheet->owner?->name.'\'s timesheet' }}</x-slot:heading>
    <x-slot:lead>Week of {{ $week->format('j M') }} to {{ $week->addDays(6)->format('j M Y') }}. Once approved the sheet is locked, and only approved time counts towards utilisation.</x-slot:lead>
    <x-slot:actions>
        @if ($own)
            <x-ds.button variant="quiet" icon="arrow-left" :href="route('timesheets.index', ['week' => $previous])">Previous week</x-ds.button>
            <x-ds.button variant="quiet" icon="arrow-right" :href="route('timesheets.index', ['week' => $next])">Next week</x-ds.button>
        @endif
        @can('viewAny', \App\Models\Timesheet::class)<x-ds.button variant="quiet" icon="users" :href="route('timesheets.team')">Everyone's time</x-ds.button>@endcan
    </x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <dl class="sp-readouts">
            <div><dt>State</dt><dd><x-ds.badge :tone="$tone($sheet->status)">{{ $sheet->status->label() }}</x-ds.badge></dd></div>
            <div><dt>Logged this week</dt><dd>{{ $dur($sheet->total_minutes) }}</dd></div>
            <div><dt>Weekly capacity</dt><dd>{{ $dur($capacity) }}</dd></div>
            <div><dt>Share of capacity</dt><dd>{{ $capacity > 0 ? (int) round(100 * $sheet->total_minutes / $capacity) : 0 }}%</dd></div>
        </dl>
        @if ($sheet->decision_note)<x-ds.alert tone="{{ $sheet->status->value === 'rejected' ? 'warn' : 'info' }}" title="{{ $sheet->decider?->name }} wrote">{{ $sheet->decision_note }}</x-ds.alert>@endif

        <section class="rg-section" aria-labelledby="entries">
            <h2 id="entries">Time logged</h2>
            @if ($entries->isEmpty())
                <p class="ds-muted">Nothing is logged for this week yet.</p>
            @else
                <x-ds.table caption="Time logged in the week of {{ $week->format('j M Y') }}">
                    <x-slot:head><tr><th scope="col">Day</th><th scope="col">Activity</th><th scope="col">Contract</th><th scope="col">Call</th><th scope="col">Notes</th><th scope="col" class="is-num">Time</th>@if ($editable)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($entries as $e)
                        <tr>
                            <td data-label="Day" class="rg-code">{{ $e->work_date->format('D j M') }}</td>
                            <td data-label="Activity">{{ $e->activity->label() }}</td>
                            <td data-label="Contract">{{ $e->contract?->reference ?? 'None' }}</td>
                            <td data-label="Call">{{ $e->call?->reference ?? 'None' }}</td>
                            <td data-label="Notes">{{ $e->notes }}</td>
                            <td data-label="Time" class="is-num rg-code">{{ $dur($e->minutes) }}</td>
                            @if ($editable)<td data-label="Actions"><form method="POST" action="{{ route('timesheets.entries.destroy', [$sheet, $e]) }}">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="x-circle">Remove</x-ds.button></form></td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif
        </section>

        @if ($editable)
            <x-ds.panel title="Log time">
                <form method="POST" action="{{ route('timesheets.entries.store', $sheet) }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.select label="Day" name="work_date" :options="$days->mapWithKeys(fn ($d) => [$d->toDateString() => $d->format('l j M')])->all()" id="entry-day" />
                        <x-ds.select label="Activity" name="activity" :options="collect($activities)->mapWithKeys(fn ($a) => [$a->value => $a->label()])->all()" id="entry-activity" />
                        <x-ds.input label="Hours" name="hours" type="number" min="0" max="24" :value="old('hours', 0)" id="entry-hours" />
                        <x-ds.input label="Minutes" name="minutes" type="number" min="0" max="59" :value="old('minutes', 0)" id="entry-minutes" />
                        <x-ds.select label="Contract" name="sla_contract_id" :options="$contracts->mapWithKeys(fn ($c) => [$c->id => $c->reference.' '.$c->title])->all()" placeholder="None" id="entry-contract" />
                        <x-ds.input label="Call reference" name="call" :value="old('call')" maxlength="20" id="entry-call" hint="Optional, for example CALL-000012." />
                        <div class="rg-span"><x-ds.input label="Notes" name="notes" :value="old('notes')" maxlength="500" id="entry-notes" /></div>
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Add it</x-ds.button></div>
                </form>
                <form method="POST" action="{{ route('timesheets.submit', $sheet) }}" class="rg-form">@csrf<x-ds.button type="submit" icon="send">Submit the week for approval</x-ds.button></form>
            </x-ds.panel>
        @endif

        @if ($sheet->status->value === 'submitted' && ! $own)
            @can('approve', \App\Models\Timesheet::class)
                <x-ds.panel title="Decide">
                    <form method="POST" action="{{ route('timesheets.decide', $sheet) }}" class="rg-form">
                        @csrf
                        <x-ds.textarea label="A note for {{ $sheet->owner?->name }}" name="note" rows="2" maxlength="1000" id="decide-note" />
                        <div class="rg-form__buttons">
                            <button type="submit" name="decision" value="approve" class="ds-btn ds-btn--primary"><x-ds.icon name="check" :size="20" />Approve and lock</button>
                            <button type="submit" name="decision" value="reject" class="ds-btn ds-btn--quiet"><x-ds.icon name="x-circle" :size="20" />Send back</button>
                        </div>
                    </form>
                </x-ds.panel>
            @endcan
        @endif
    </div>
</x-account-layout>
