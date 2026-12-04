<x-account-layout>
    <x-slot:title>Reports</x-slot:title>
    <x-slot:heading>Reports</x-slot:heading>
    <x-slot:lead>Choose a report, pick its columns and filters, then read it, print it or export it. A report shows only what your role may see.</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="chart" :href="route('dashboards.index')">Dashboards</x-ds.button>
    </x-slot:actions>

    <div class="rg-page">
        @if ($sections === [])
            <x-ds.empty-state title="No reports for your role yet" icon="list">Reports open when your role may see the data behind them. Ask an administrator for a role if you need one.</x-ds.empty-state>
        @endif

        @foreach ($sections as $section => $list)
            <section class="rg-section" aria-labelledby="rp-{{ \Illuminate\Support\Str::slug($section) }}">
                <h2 id="rp-{{ \Illuminate\Support\Str::slug($section) }}">{{ $section }}</h2>
                <ul class="rp-catalogue">
                    @foreach ($list as $definition)
                        <li>
                            <a href="{{ route('reports.show', $definition->key()) }}">{{ $definition->label() }}</a>
                            <p>{{ $definition->description() }}</p>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach

        @if ($saved->isNotEmpty())
            <section class="rg-section" aria-labelledby="rp-saved">
                <h2 id="rp-saved">Saved reports</h2>
                <ul class="rp-saved">
                    @foreach ($saved as $item)
                        @php($mine = $item->user_id === $user->id)
                        @php($definition = $catalogue->find($item->report_key))
                        <li class="rp-saved__item">
                            <div class="rp-saved__head">
                                <a href="{{ route('reports.saved', $item) }}">{{ $item->name }}</a>
                                <span class="rg-sub">{{ $definition?->label() }}, {{ $mine ? 'yours' : 'shared by '.($item->owner?->name ?? 'a former user') }}@if ($item->shared && $mine), shared with the organisation @endif</span>
                            </div>
                            @if ($mine)
                                @php($schedule = $item->schedules->first())
                                <div class="rp-saved__actions">
                                    @can('manage', $item)
                                        <form method="POST" action="{{ route('reports.share', $item) }}">@csrf
                                            <x-ds.button type="submit" variant="quiet" size="sm" icon="eye">{{ $item->shared ? 'Stop sharing' : 'Share with the organisation' }}</x-ds.button>
                                        </form>
                                        <form method="POST" action="{{ route('reports.forget', $item) }}">@csrf @method('DELETE')
                                            <x-ds.button type="submit" variant="quiet" size="sm" icon="trash">Remove</x-ds.button>
                                        </form>
                                    @endcan
                                </div>
                                <details class="rp-schedule">
                                    <summary>@if ($schedule) Schedule: {{ \App\Models\ReportSchedule::FREQUENCIES[$schedule->frequency] ?? $schedule->frequency }}, {{ \App\Models\ReportSchedule::FORMATS[$schedule->format] ?? $schedule->format }} @else Keep a schedule @endif</summary>
                                    <form method="POST" action="{{ route('reports.schedule', $item) }}" class="rp-schedule__form">@csrf
                                        <x-ds.select label="How often" name="frequency" :id="'freq-'.$item->id" :options="\App\Models\ReportSchedule::FREQUENCIES" :selected="$schedule?->frequency ?? 'weekly'" />
                                        <x-ds.select label="File" name="format" :id="'fmt-'.$item->id" :options="\App\Models\ReportSchedule::FORMATS" :selected="$schedule?->format ?? 'csv'" />
                                        <x-ds.button type="submit" size="sm" icon="calendar">Keep schedule</x-ds.button>
                                    </form>
                                    @if ($schedule)
                                        <form method="POST" action="{{ route('reports.unschedule', $item) }}">@csrf @method('DELETE')
                                            <x-ds.button type="submit" variant="quiet" size="sm">Remove the schedule</x-ds.button>
                                        </form>
                                    @endif
                                    <p class="rg-summary">Sent to you only, by e-mail, when the host next runs the scheduled reports (hourly). It stops when you lose the right to export this report.</p>
                                </details>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-account-layout>
