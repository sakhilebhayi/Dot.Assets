@php
    $money = fn (int $c) => \App\Support\Cents::format($c);
    $fact = fn (string $label, $value, bool $num = false) => ['label' => $label, 'value' => $value, 'num' => $num];
    $facts = [
        $fact('Asset number', $asset->asset_number, true), $fact('Barcode', $asset->barcode ?: 'None', true), $fact('RFID tag', $asset->rfid_tag ?: 'None', true), $fact('Serial number', $asset->serial_number ?: 'None', true),
        $fact('Category', $asset->category?->name ?: 'None'), $fact('Manufacturer', $asset->manufacturer ?: 'None'), $fact('Model', $asset->model ?: 'None'),
        $fact('Department', $asset->department?->name ?: 'None'), $fact('Cost centre', $asset->costCentre ? $asset->costCentre->code.' '.$asset->costCentre->name : 'None'),
        $fact('Location', $asset->location?->path() ?: 'None'), $fact('Previous location', $asset->previousLocation?->path() ?: 'None'),
        $fact('Custodian', $asset->custodian?->name ?: 'None'), $fact('Previous custodian', $asset->previousCustodian?->name ?: 'None'),
        $fact('Acquired', $asset->acquisition_date?->format('j M Y') ?: 'Not recorded'), $fact('Acquisition cost', $money($asset->acquisition_cost_cents), true), $fact('Current value', $money($asset->current_value_cents), true),
        $fact('Depreciation', $asset->depreciation_method === 'straight_line' ? 'Straight line over '.$asset->useful_life_months.' months' : 'None'), $fact('Salvage value', $money($asset->salvage_value_cents), true),
        $fact('Useful life', match (true) {
            $asset->useful_life_months === null => 'Not recorded',
            $asset->useful_life_months % 12 === 0 => trans_choice(':count month|:count months', $asset->useful_life_months, ['count' => $asset->useful_life_months]).' ('.trans_choice(':count year|:count years', intdiv($asset->useful_life_months, 12), ['count' => intdiv($asset->useful_life_months, 12)]).')',
            default => trans_choice(':count month|:count months', $asset->useful_life_months, ['count' => $asset->useful_life_months]),
        }, true),
        $fact('Financial reference', $asset->financial_reference ?: 'None', true), $fact('GL account', $asset->gl_account ?: 'None', true),
        $fact('Supplier', $asset->supplier ?: 'None'), $fact('Purchase order', $asset->purchase_order ?: 'None', true), $fact('Invoice', $asset->invoice_reference ?: 'None', true),
        $fact('Warranty ends', $asset->warranty_expires_on?->format('j M Y') ?: 'None'),
        $fact('Status', $asset->status->label()), $fact('Condition', $scale->label($asset->condition)), $fact('Ownership', $asset->ownership->label()),
        $fact('Last assessed', $asset->last_assessed_on?->format('j M Y') ?: 'Never'), $fact('Last verified', $asset->last_verified_at?->setTimezone(config('app.timezone'))->format('j M Y') ?: 'Never'),
    ];
    $tz = config('app.timezone');
@endphp
<x-account-layout>
    <x-slot:title>{{ $asset->asset_number }}</x-slot:title>
    <x-slot:heading>{{ $asset->description }}</x-slot:heading>
    <x-slot:lead>{{ $asset->asset_number }}</x-slot:lead>
    <x-slot:actions>
        @if ($can['update'] && ! $asset->isArchived() && ! $asset->lifecycle->isFinal())<x-ds.button icon="edit" :href="route('assets.edit', $asset)">Edit</x-ds.button>@endif
        @if ($can['assess'] && ! $asset->isArchived())<x-ds.button variant="quiet" icon="sliders" :href="route('conditions.assess', $asset)">Assess</x-ds.button>@endif
        @if ($can['move'])<x-ds.button variant="quiet" icon="truck" :href="route('movements.create', ['asset' => $asset->id])">Move</x-ds.button>@endif
        @if ($can['dispose'])<x-ds.button variant="quiet" icon="return" :href="route('disposals.create', ['asset' => $asset->id])">Dispose</x-ds.button>@endif
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('assets.index')">Back to the register</x-ds.button>
    </x-slot:actions>

    <div class="rg-page">
        <div class="cr-state" data-state="{{ $asset->pending_approval ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">
                @if ($asset->isArchived()) This asset is archived.
                @elseif ($asset->pending_approval) This asset waits for someone else to approve it.
                @else {{ $asset->lifecycle->label() }}.@endif
            </span>
            <span class="cr-state__note">@include('register.partials.lifecycle-badge', ['asset' => $asset])</span>
        </div>

        <x-ds.tabs :tabs="['details' => 'Details', 'history' => 'History ('.$changes->count().')', 'requests' => 'Requests ('.$approvals->count().')', 'condition' => 'Condition ('.$assessments->count().')', 'movements' => 'Movements ('.$moves->count().')', 'documents' => 'Documents ('.\App\View\Components\DocumentsPanel::count($asset).')']" label="About this asset">
            <x-ds.tab-panel id="details">
                <dl class="rg-facts">
                    @foreach ($facts as $f)
                        <div><dt>{{ $f['label'] }}</dt><dd @class(['is-num' => $f['num']])>{{ $f['value'] }}</dd></div>
                    @endforeach
                </dl>
                @if ($asset->notes)<x-ds.panel title="Notes"><p style="white-space: pre-line">{{ $asset->notes }}</p></x-ds.panel>@endif
            </x-ds.tab-panel>

            <x-ds.tab-panel id="history">
                @if ($changes->isEmpty())
                    <x-ds.empty-state title="No changes recorded" icon="clock">Every change to this asset is listed here once it happens.</x-ds.empty-state>
                @else
                    <ol class="rg-history" aria-label="Changes to this asset, newest first">
                        @foreach ($changes as $change)
                            <li>
                                <span>@include('register.partials.change-line', ['field' => $change->field, 'previous' => $change->previous_value, 'new' => $change->new_value, 'names' => $names])</span>
                                <span class="rg-history__meta">
                                    <time datetime="{{ $change->created_at->toIso8601String() }}">{{ $change->created_at->setTimezone($tz)->format('j M Y, H:i') }}</time>
                                    by {{ $change->user?->name ?? 'unknown' }} ({{ $change->source }})@if ($change->approval_status), {{ $change->approval_status }}@endif@if ($change->reason). Reason: {{ $change->reason }}@endif
                                </span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-ds.tab-panel>

            <x-ds.tab-panel id="condition">
                @if ($assessments->isEmpty())
                    <x-ds.empty-state title="Not assessed yet" icon="sliders">Each assessment of the asset's condition is listed here, newest first.</x-ds.empty-state>
                @else
                    <ol class="rc-history">
                        @foreach ($assessments as $a)
                            <li><span class="rg-code">{{ $a->assessed_on->format('j M Y') }}</span> {{ $a->assessor?->name }} found it <strong>{{ $a->grade ?: $scale->label($a->condition) }}</strong>@if ($a->previous_condition), it was {{ $scale->label($a->previous_condition) }}@endif. @if ($a->deteriorated)<x-ds.badge tone="cau">Dropped</x-ds.badge>@endif @if ($a->notes)<span class="rg-sub">{{ $a->notes }}</span>@endif</li>
                        @endforeach
                    </ol>
                @endif
                @php($conditionPhotos = $assessments->flatMap(fn ($a) => $a->photos->map(fn ($p) => ['photo' => $p, 'on' => $a->assessed_on])))
                @if ($conditionPhotos->isNotEmpty() || count($scanPhotos) > 0)
                    <x-ds.panel title="Photographs">
                        <ul class="rc-history" aria-label="Photographs of this asset">
                            @foreach ($conditionPhotos as $item)<li><a href="{{ route('conditions.photos.show', $item['photo']) }}">Condition photograph, assessed {{ $item['on']->format('j M Y') }}</a></li>@endforeach
                            @foreach ($scanPhotos as $item)<li><a href="{{ $item['url'] }}">Scan photograph, {{ \Illuminate\Support\Carbon::parse($item['when'])->setTimezone($tz)->format('j M Y') }} ({{ $item['project'] }})</a></li>@endforeach
                        </ul>
                    </x-ds.panel>
                @endif
                @foreach ($disposals as $d)<p class="rg-sub">Disposal <a href="{{ route('disposals.show', $d) }}">{{ $d->reference }}</a>: {{ $d->status->label() }}.</p>@endforeach
            </x-ds.tab-panel>

            <x-ds.tab-panel id="movements">
                @if ($moves->isEmpty())
                    <x-ds.empty-state title="Never moved" icon="truck">Every movement of this asset is listed here with where it went.</x-ds.empty-state>
                @else
                    <ol class="rc-history">
                        @foreach ($moves as $i)
                            <li><a href="{{ route('movements.show', $i->movement) }}">{{ $i->movement->reference }}</a>: {{ $i->movement->status->label() }}, {{ $i->status->label() }}. Requested by {{ $i->movement->requester?->name }} for {{ $i->movement->planned_on->format('j M Y') }}.@if ($i->outcome_note)<span class="rg-sub">{{ $i->outcome_note }}</span>@endif</li>
                        @endforeach
                    </ol>
                @endif
            </x-ds.tab-panel>

            <x-ds.tab-panel id="documents">
                <x-documents-panel :subject="$asset" />
            </x-ds.tab-panel>

            <x-ds.tab-panel id="requests">
                @if ($approvals->isEmpty())
                    <x-ds.empty-state title="No requests" icon="check-circle">Changes that need a second person's approval appear here.</x-ds.empty-state>
                @else
                    <ol class="rg-history" aria-label="Requests for this asset">
                        @foreach ($approvals as $r)
                            <li>
                                <span class="rg-history__what">{{ $r->kind->label() }} <x-ds.badge :tone="$r->status->value === 'approved' ? 'pos' : ($r->status->value === 'rejected' ? 'crit' : 'cau')">{{ $r->status->label() }}</x-ds.badge></span>
                                <span class="rg-history__meta">Asked by {{ $r->proposer?->name ?? 'unknown' }} on {{ $r->created_at->setTimezone($tz)->format('j M Y, H:i') }}. Reason: {{ $r->reason }}@if ($r->decided_at). {{ $r->status->label() }} by {{ $r->decider?->name ?? 'unknown' }}@if ($r->decision_note): {{ $r->decision_note }}@endif @endif</span>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-ds.tab-panel>
        </x-ds.tabs>

        @if ($can['transition'] && ! $asset->isArchived() && ! $asset->pending_approval && $next !== [])
            <x-ds.panel title="Move it through its lifecycle">
                <form method="POST" action="{{ route('assets.transition', $asset) }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.select label="Next stage" name="to" required :options="collect($next)->mapWithKeys(fn ($s) => [$s->value => $s->label().($s->needsApproval() ? ' (needs approval)' : '')])->all()" />
                        <x-ds.input label="Why" name="reason" id="transition-reason" required hint="Kept with the change." />
                    </div>
                    @if (collect($next)->contains(fn ($s) => $s->value === 'disposed'))
                        <x-ds.checkbox name="write_off" value="1" label="This is a write-off" hint="Only for a disposal: the asset is lost, stolen or has no value left." />
                    @endif
                    <div class="rg-actions"><x-ds.button type="submit" variant="quiet" icon="arrow-right">Move it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($can['archive'])
            <x-ds.panel :title="$asset->isArchived() ? 'Restore this asset' : 'Archive this asset'">
                <form method="POST" action="{{ route($asset->isArchived() ? 'assets.restore' : 'assets.archive', $asset) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why" name="reason" id="archive-reason" required hint="{{ $asset->isArchived() ? 'Kept with the change.' : 'Only an asset that is planned or disposed can be archived. Nothing is deleted.' }}" />
                    <div class="rg-actions"><x-ds.button type="submit" variant="{{ $asset->isArchived() ? 'quiet' : 'danger' }}" icon="{{ $asset->isArchived() ? 'undo' : 'ban' }}">{{ $asset->isArchived() ? 'Restore' : 'Archive' }}</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
