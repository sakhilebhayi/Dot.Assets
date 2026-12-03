@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Import {{ $batch->id }}</x-slot:title>
    <x-slot:heading>{{ $batch->original_name }}</x-slot:heading>
    <x-slot:lead>{{ $batch->kind->label() }}, uploaded by {{ $uploader?->name ?? 'someone who has since left' }} on {{ $batch->created_at->setTimezone($tz)->format('j M Y, H:i') }}.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('imports.index')">All imports</x-ds.button></x-slot:actions>

    <div class="rg-page" @if ($progress['busy']) data-poll-url="{{ route('imports.status', $batch) }}" data-poll-status="{{ $batch->status->value }}" @endif>
        @include('register.imports.partials.steps', ['batch' => $batch])

        <div class="im-state" role="status" aria-live="polite">
            <x-ds.badge :tone="$batch->status->tone()">{{ $batch->status->label() }}</x-ds.badge>
            @if ($progress['busy'])
                <span><span data-poll-phase>{{ $progress['phase'] ?? 'Working' }}</span>: <span class="rg-code" data-poll-done>{{ number_format($progress['done']) }}</span> rows so far. This page updates by itself.</span>
            @endif
        </div>

        @if (session('error'))<x-ds.alert tone="crit">{{ session('error') }}</x-ds.alert>@endif
        @foreach (['decision', 'submit', 'validate', 'cancel', 'rollback', 'note', 'reason'] as $key)
            @error($key)<x-ds.alert tone="crit">@foreach ((array) $errors->get($key) as $line){{ $line }} @endforeach</x-ds.alert>@enderror
        @endforeach
        @if ($batch->message)<x-ds.alert tone="{{ $batch->status->value === 'failed' ? 'crit' : 'info' }}">{{ $batch->message }}</x-ds.alert>@endif
        @if ($batch->status === \App\Enums\ImportStatus::Rejected)<x-ds.alert tone="cau" title="Rejected by {{ $decider?->name ?? 'someone' }}">{{ $batch->decision_note }} Nothing was imported.</x-ds.alert>@endif
        @if ($batch->status === \App\Enums\ImportStatus::Applied)<x-ds.alert tone="pos" title="Imported">Approved by {{ $decider?->name ?? 'someone' }} on {{ $batch->decided_at?->setTimezone($tz)->format('j M Y, H:i') }}. {{ number_format($batch->create_count) }} created, {{ number_format($batch->update_count) }} updated, {{ number_format($batch->unchanged_count) }} unchanged.</x-ds.alert>@endif
        @if ($batch->status === \App\Enums\ImportStatus::RolledBack)<x-ds.alert tone="info" title="Rolled back">Rolled back on {{ $batch->rolled_back_at?->setTimezone($tz)->format('j M Y, H:i') }}. Everything it created was removed and everything it changed was put back.</x-ds.alert>@endif

        @if ($batch->validated_at)
            <dl class="rg-facts" aria-label="What the check found">
                <div><dt>Rows</dt><dd class="is-num">{{ number_format($batch->total_rows) }}</dd></div>
                <div><dt>Ready</dt><dd class="is-num">{{ number_format($batch->valid_rows) }}</dd></div>
                <div><dt>With errors</dt><dd class="is-num">{{ number_format($batch->error_rows) }}</dd></div>
                <div><dt>With warnings</dt><dd class="is-num">{{ number_format($batch->warning_rows) }}</dd></div>
                <div><dt>Duplicates</dt><dd class="is-num">{{ number_format($batch->duplicate_rows) }}</dd></div>
                <div><dt>To create</dt><dd class="is-num">{{ number_format($batch->create_count) }}</dd></div>
                @if ($batch->kind->updatesExisting())
                    <div><dt>To update</dt><dd class="is-num">{{ number_format($batch->update_count) }}</dd></div>
                    <div><dt>Unchanged</dt><dd class="is-num">{{ number_format($batch->unchanged_count) }}</dd></div>
                @endif
            </dl>
        @endif

        @if ($can['upload'] && in_array($batch->status->value, ['uploaded', 'mapped', 'validated', 'awaiting_approval', 'failed'], true))
            <div class="rg-actions">
                @if (in_array($batch->status->value, ['uploaded', 'mapped', 'validated'], true))
                    <x-ds.button variant="quiet" icon="sliders" :href="route('imports.mapping', $batch)">{{ $batch->mapping ? 'Change the columns' : 'Match the columns' }}</x-ds.button>
                @endif
                @if ($batch->mapping && in_array($batch->status->value, ['mapped', 'validated'], true))
                    <form method="POST" action="{{ route('imports.validate', $batch) }}">@csrf<x-ds.button type="submit" :variant="$batch->status->value === 'mapped' ? 'primary' : 'quiet'" icon="check">{{ $batch->status->value === 'mapped' ? 'Check the file' : 'Check it again' }}</x-ds.button></form>
                @endif
                @if ($batch->status === \App\Enums\ImportStatus::Validated && $batch->error_rows === 0 && $batch->total_rows > 0)
                    <form method="POST" action="{{ route('imports.submit', $batch) }}">@csrf<x-ds.button type="submit" icon="check-circle">Send for approval</x-ds.button></form>
                @endif
                <form method="POST" action="{{ route('imports.cancel', $batch) }}">@csrf<x-ds.button type="submit" variant="danger" icon="x-circle">Cancel this import</x-ds.button></form>
            </div>
            @if ($batch->status === \App\Enums\ImportStatus::Validated && $batch->error_rows > 0)
                <p class="ds-muted">An import is all rows or none, so the {{ number_format($batch->error_rows) }} row{{ $batch->error_rows === 1 ? '' : 's' }} with errors must be put right in the file. Download the report, correct the file and upload it again.</p>
            @endif
            @if ($batch->status === \App\Enums\ImportStatus::AwaitingApproval)<p class="ds-muted">Waiting for someone other than {{ $uploader?->name ?? 'the uploader' }} to approve it.</p>@endif
        @endif

        @if ($can['decide'])
            <x-ds.panel title="Your decision">
                <p>{{ number_format($batch->create_count) }} {{ $batch->kind->updatesExisting() ? 'to create and '.number_format($batch->update_count).' to update' : 'lines to keep' }}. Nothing is imported until you approve, and then it goes in whole or not at all.</p>
                <form method="POST" action="{{ route('imports.decide', $batch) }}" class="rg-decide">
                    @csrf
                    <x-ds.input label="Note" name="note" id="decision-note" hint="Required when you reject." />
                    <div class="rg-decide__buttons">
                        <x-ds.button type="submit" name="decision" value="approve" icon="check">Approve and import</x-ds.button>
                        <x-ds.button type="submit" name="decision" value="reject" variant="danger" icon="x-circle">Reject</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @endif

        @if ($can['rollback'])
            <x-ds.panel title="Roll back">
                <p>Removes what this import created and puts back what it changed, but only if nothing has touched those records since. If anything has, nothing is changed and you are told what.</p>
                <form method="POST" action="{{ route('imports.rollback', $batch) }}" class="rg-decide">
                    @csrf
                    <x-ds.input label="Why" name="reason" id="rollback-reason" required />
                    <x-ds.button type="submit" variant="danger" icon="undo">Roll back this import</x-ds.button>
                </form>
            </x-ds.panel>
        @endif

        @if ($batch->validated_at)
            <section aria-labelledby="report-h" class="rg-section">
                <div class="rg-section__head">
                    <h2 id="report-h">Report</h2>
                    <x-ds.button variant="quiet" icon="download" :href="route('imports.report', $batch)">Download the report</x-ds.button>
                </div>
                <nav class="rg-tabs" aria-label="Show">
                    <a href="{{ route('imports.show', $batch) }}" @if ($severity === null) aria-current="page" @endif>Everything</a>
                    <a href="{{ route('imports.show', ['batch' => $batch, 'severity' => 'error']) }}" @if ($severity === 'error') aria-current="page" @endif>Errors</a>
                    <a href="{{ route('imports.show', ['batch' => $batch, 'severity' => 'warning']) }}" @if ($severity === 'warning') aria-current="page" @endif>Warnings</a>
                </nav>
                @if ($issues->isEmpty())
                    <x-ds.empty-state title="{{ $severity ? 'No '.$severity.'s' : 'Nothing to report' }}" icon="check-circle">Every row passed the check.</x-ds.empty-state>
                @else
                    <x-ds.table caption="Problems found in the file">
                        <x-slot:head><tr><th scope="col" class="is-num">Row</th><th scope="col">Kind</th><th scope="col">Problem</th><th scope="col">Value found</th></tr></x-slot:head>
                        @foreach ($issues as $i)
                            <tr>
                                <td data-label="Row" class="is-num rg-code">{{ $i->row_number === 0 ? 'File' : $i->row_number }}</td>
                                <td data-label="Kind"><x-ds.badge :tone="$i->severity === 'error' ? 'crit' : 'cau'" :icon="$i->severity === 'error' ? 'x-octagon' : 'alert-triangle'">{{ $i->severity === 'error' ? 'Error' : 'Warning' }}</x-ds.badge></td>
                                <td data-label="Problem">{{ $i->message }}</td>
                                <td data-label="Value found" class="rg-code">{{ $i->value }}</td>
                            </tr>
                        @endforeach
                    </x-ds.table>
                    <x-ds.pagination :paginator="$issues" />
                    @if ($batch->issue_count > (int) config('assets.import.issues_stored_max'))<p class="ds-muted">There are {{ number_format($batch->issue_count) }} problems; the first {{ number_format((int) config('assets.import.issues_stored_max')) }} are kept. Correct these and check again.</p>@endif
                @endif
            </section>
        @endif
    </div>
</x-account-layout>
