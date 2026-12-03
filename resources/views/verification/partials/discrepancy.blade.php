@php
    $detail = $d->detail ?? [];
    $loc = fn ($id) => $id === null ? 'no place' : ($names['locations'][(int) $id] ?? 'a place that is gone');
    $cust = fn ($id) => $id === null ? 'nobody named' : ($names['custodians'][(int) $id] ?? 'someone who is gone');
    $sentence = match ($d->type) {
        \App\Enums\DiscrepancyType::LocationMismatch => 'Registered in '.$loc($detail['registered_location_id'] ?? null).'. Found in '.$loc($detail['found_location_id'] ?? null).'.',
        \App\Enums\DiscrepancyType::ConditionChange => 'Registered as '.($detail['registered'] ?? '?').'. Found '.($detail['found'] ?? '?').'.',
        \App\Enums\DiscrepancyType::CustodianMismatch => 'Registered to '.$cust($detail['registered_custodian_id'] ?? null).'. Found with '.$cust($detail['found_custodian_id'] ?? null).'.',
        \App\Enums\DiscrepancyType::NotFound => 'The verifier could not find it'.(isset($detail['expected_location_id']) ? ' in '.$loc($detail['expected_location_id']) : '').'.',
        \App\Enums\DiscrepancyType::NotScanned => 'In scope, but nobody scanned it before the project closed.',
        \App\Enums\DiscrepancyType::Unregistered => 'The code '.($detail['code'] ?? '').' is not in the register.',
        \App\Enums\DiscrepancyType::OutsideScope => 'It belongs outside this project\'s department, cost centre or location.',
        \App\Enums\DiscrepancyType::ChangedSinceDownload => 'The register changed after the verifier downloaded the list. Check it again.',
        \App\Enums\DiscrepancyType::InactiveAssetFound => 'It is retired or disposed in the register, yet it was found.',
    };
@endphp
<li class="vf-item" id="discrepancy-{{ $d->id }}">
    <div class="vf-item__head">
        <strong>{{ $d->type->label() }}</strong>
        <x-ds.badge :tone="['open' => 'cau', 'accepted' => 'pos', 'resolved' => 'neutral'][$d->status->value]">{{ $d->status->label() }}</x-ds.badge>
    </div>
    <p>@if ($d->asset)<a href="{{ route('assets.show', $d->asset) }}">{{ $d->asset->asset_number }}</a> {{ $d->asset->description }}. @endif{{ $sentence }}</p>
    <p class="rg-sub">@if ($d->record)Found by {{ $d->record->verifier?->name }} on {{ $d->record->verified_at->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}.@if ($d->record->notes) “{{ $d->record->notes }}”@endif @endif
        @if ($d->status !== \App\Enums\DiscrepancyStatus::Open)Decided {{ $d->decided_at?->setTimezone(config('app.timezone'))->format('j M Y, H:i') }}@if ($d->decision_note): {{ $d->decision_note }}@endif.@if ($d->register_changed) The register was updated.@endif @endif</p>
    @error('discrepancy_'.$d->id)<x-ds.alert tone="crit">{{ $message }}</x-ds.alert>@enderror
    @if ($canDecide && $d->status === \App\Enums\DiscrepancyStatus::Open)
        <form method="POST" action="{{ route('verification.discrepancies.decide', $d) }}" class="rg-decide">
            @csrf
            <x-ds.input label="Note" name="note" :id="'note-'.$d->id" maxlength="500" hint="Needed to resolve without changing the register." :value="''" />
            <div class="rg-decide__buttons">
                <x-ds.button type="submit" name="decision" value="accept" size="sm" icon="check">Accept{{ $d->type->changesRegister() || in_array($d->type, [\App\Enums\DiscrepancyType::NotFound, \App\Enums\DiscrepancyType::NotScanned], true) ? ' and update the register' : '' }}</x-ds.button>
                <x-ds.button type="submit" name="decision" value="resolve" variant="quiet" size="sm" icon="x-circle">Resolve, no change</x-ds.button>
            </div>
        </form>
    @endif
</li>
