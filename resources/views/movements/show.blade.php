@php
    $tz = config('app.timezone');
    $tone = ['requested' => 'info', 'approved' => 'info', 'in_transit' => $overdue ? 'cau' : 'info', 'completed' => 'pos', 'rejected' => 'crit', 'cancelled' => 'neutral'][$movement->status->value];
    $received = $items->where('status', \App\Enums\MovementItemStatus::Received)->count() + $items->where('status', \App\Enums\MovementItemStatus::Applied)->count();
    $going = collect([
        'Department' => $movement->toDepartment?->name, 'Cost centre' => $movement->toCostCentre ? $movement->toCostCentre->code.' '.$movement->toCostCentre->name : null,
        'Location' => $movement->toLocation?->path(), 'Custodian' => $movement->toCustodian?->name,
    ])->filter();
@endphp
<x-account-layout>
    <x-slot:title>{{ $movement->reference }}</x-slot:title>
    <x-slot:heading>{{ $movement->reference }}</x-slot:heading>
    <x-slot:lead>{{ $items->count() }} {{ \Illuminate\Support\Str::plural('asset', $items->count()) }} to {{ $going->implode(', ') }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('movements.index')">Back to the movements</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('movement')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @if ($overdue)<x-ds.alert tone="cau" title="Past the day it was expected">It was expected on {{ $movement->expected_arrival_on->format('j M Y') }} and has not been confirmed. Scan the assets where they arrived, or cancel the movement.</x-ds.alert>@endif

        <div class="cr-state" data-state="{{ $movement->status->value === 'completed' ? 'clear' : ($movement->status->isOpen() ? 'attention' : 'clear') }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $movement->status->label() }}.@if ($movement->status === \App\Enums\MovementStatus::InTransit) {{ $received }} of {{ $items->count() }} scanned at the other end.@endif</span>
        </div>

        <dl class="rg-facts">
            <div><dt>Requested by</dt><dd>{{ $movement->requester?->name }}</dd></div>
            <div><dt>Why</dt><dd>{{ $movement->reason }}</dd></div>
            @foreach ($going as $label => $value)<div><dt>New {{ mb_strtolower($label) }}</dt><dd>{{ $value }}</dd></div>@endforeach
            <div><dt>Leaves on</dt><dd class="is-num">{{ $movement->planned_on->format('j M Y') }}</dd></div>
            <div><dt>Expected on</dt><dd class="is-num">{{ $movement->expected_arrival_on?->format('j M Y') ?? 'Not set' }}</dd></div>
            @if ($movement->decided_at)<div><dt>{{ $movement->status === \App\Enums\MovementStatus::Rejected ? 'Rejected by' : 'Approved by' }}</dt><dd>{{ $movement->decider?->name }}, {{ $movement->decided_at->setTimezone($tz)->format('j M Y') }}@if ($movement->decision_note)<span class="rg-sub">{{ $movement->decision_note }}</span>@endif</dd></div>@endif
            @if ($movement->received_at)<div><dt>Confirmed</dt><dd>{{ $movement->received_at->setTimezone($tz)->format('j M Y, H:i') }}@if ($movement->received_on_behalf), on behalf of the custodian, who does not sign in @endif</dd></div>@endif
            @if ($movement->close_note)<div><dt>Cancelled because</dt><dd>{{ $movement->close_note }}</dd></div>@endif
        </dl>

        @if ($can['decide'])
            <x-ds.panel title="Approve or reject">
                <form method="POST" action="{{ route('movements.decide', $movement) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Note" name="note" maxlength="500" hint="Needed to reject it." />
                    <div class="rg-form__buttons">
                        <x-ds.button type="submit" name="decision" value="approve" icon="check">Approve</x-ds.button>
                        <x-ds.button type="submit" name="decision" value="reject" variant="quiet" icon="x-circle">Reject</x-ds.button>
                    </div>
                </form>
            </x-ds.panel>
        @elseif ($movement->status === \App\Enums\MovementStatus::Requested && $isRequester)
            <p class="ds-muted">You asked for this, so someone else has to approve it.</p>
        @endif

        @if ($can['dispatch'])
            <x-ds.panel title="Send it off">
                <form method="POST" action="{{ route('movements.dispatch', $movement) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Expected to arrive on" name="expected_arrival_on" type="date" :value="$movement->expected_arrival_on?->toDateString()" required hint="The movement is flagged once this day has passed without it being confirmed." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="truck">The assets have left</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="lines">
            <h2 id="lines">Assets</h2>
            <x-ds.table caption="Assets in {{ $movement->reference }}">
                <x-slot:head><tr><th scope="col">Asset</th><th scope="col">From</th><th scope="col">At the other end</th></tr></x-slot:head>
                @foreach ($items as $item)
                    <tr>
                        <td data-label="Asset"><a href="{{ route('assets.show', $item->asset_id) }}">{{ $item->asset?->asset_number }}</a><span class="rg-sub">{{ $item->asset?->description }}</span></td>
                        <td data-label="From">{{ collect([$item->fromLocation?->path(), $item->fromDepartment?->name, $item->fromCustodian?->name])->filter()->implode(', ') ?: 'Nothing recorded' }}</td>
                        <td data-label="At the other end">
                            <x-ds.badge :tone="['pending' => 'neutral', 'received' => 'info', 'applied' => 'pos', 'not_received' => 'cau', 'skipped' => 'crit'][$item->status->value]">{{ $item->status->label() }}</x-ds.badge>
                            @if ($item->scanned_at)<span class="rg-sub">Scanned {{ $item->scanned_at->setTimezone($tz)->format('j M, H:i') }}</span>@endif
                            @if ($item->outcome_note)<span class="rg-sub">{{ $item->outcome_note }}</span>@endif
                        </td>
                    </tr>
                @endforeach
            </x-ds.table>
        </section>

        @if ($can['receive'])
            <x-ds.panel title="Confirm it arrived">
                <p>Scan each asset where it arrived: type or scan its number, barcode or RFID tag. Then confirm, and the register takes the new place for every asset that was scanned.</p>
                @if ($movement->toCustodian && $movement->toCustodian->user_id === null)<p class="rg-sub">{{ $movement->toCustodian->name }} does not sign in, so you confirm on their behalf.</p>@endif
                <form method="POST" action="{{ route('movements.scan', $movement) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Asset number, barcode or RFID tag" name="code" required autocomplete="off" autofocus />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="scan">It is here</x-ds.button></div>
                </form>
                <form method="POST" action="{{ route('movements.complete', $movement) }}" class="rg-form">
                    @csrf
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check" :disabled="$received === 0">Confirm the move ({{ $received }} of {{ $items->count() }} scanned)</x-ds.button></div>
                    @if ($received < $items->count() && $received > 0)<p class="rg-sub">The assets not scanned are marked not received and stay where the register says they are.</p>@endif
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="docs">
            <h2 id="docs">Supporting documents</h2>
            @if ($documents->isEmpty())
                <p class="ds-muted">None attached.</p>
            @else
                <ul class="rg-roles">
                    @foreach ($documents as $doc)<li><a href="{{ route('movements.documents.show', $doc) }}">{{ $doc->original_name }}</a> <span class="rg-sub">{{ number_format($doc->size_bytes / 1024, 0) }} KB, {{ $doc->uploader?->name }}</span></li>@endforeach
                </ul>
            @endif
            @if ($can['attach'])
                <form method="POST" action="{{ route('movements.attach', $movement) }}" enctype="multipart/form-data" class="rg-form">
                    @csrf
                    <x-ds.input label="Attach a document" name="document" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" hint="PDF, JPEG, PNG or WebP, up to 8 MB." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="upload">Attach</x-ds.button></div>
                </form>
            @endif
        </section>

        @if ($can['cancel'])
            <x-ds.panel title="Cancel the movement">
                <form method="POST" action="{{ route('movements.cancel', $movement) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why" name="note" required maxlength="500" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="danger" icon="ban">Cancel it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="trail">
            <h2 id="trail">History</h2>
            @if ($history->isEmpty())
                <p class="ds-muted">Nothing has happened yet.</p>
            @else
                <ol class="rc-history">
                    @foreach ($history as $h)
                        <li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('movement.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
</x-account-layout>
