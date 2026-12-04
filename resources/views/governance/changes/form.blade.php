@php
    $v = fn (string $k, $default = '') => old($k, $change?->{$k} ?? $default);
    $local = fn ($d) => $d?->setTimezone($tz)->format('Y-m-d\TH:i');
@endphp
<x-account-layout>
    <x-slot:title>{{ $change ? 'Edit '.$change->reference : 'Ask for a change' }}</x-slot:title>
    <x-slot:heading>{{ $change ? 'Edit '.$change->reference : 'Ask for a change' }}</x-slot:heading>
    <x-slot:lead>Say what will change, how risky it is and how it is undone. It is decided only after you submit it.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="$change ? route('changes.show', $change) : route('changes.index')">Back</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        <form method="POST" action="{{ $change ? route('changes.update', $change) : route('changes.store') }}" class="rg-form">
            @csrf
            @if ($change) @method('PUT') @endif
            <div class="rg-grid">
                <div class="rg-span"><x-ds.input label="Title" name="title" :value="$v('title')" required maxlength="200" /></div>
                <x-ds.select label="Type" name="type" :options="collect($types)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" :selected="$v('type', 'normal') instanceof \App\Enums\ChangeType ? $v('type')->value : $v('type', 'normal')" hint="A standard change is pre-approved. An emergency change is approved quickly and reviewed after." />
                <x-ds.select label="Risk" name="risk" :options="$levels" :selected="$v('risk', 2)" />
                <x-ds.select label="Impact on users" name="impact" :options="$levels" :selected="$v('impact', 2)" />
                <div class="rg-span"><x-ds.textarea label="What will change, and why" name="description" :value="$v('description')" rows="4" required maxlength="5000" /></div>
                <div class="rg-span"><x-ds.textarea label="Risk assessment" name="risk_assessment" :value="$v('risk_assessment')" rows="3" maxlength="5000" hint="What could go wrong, and how likely it is. Needed to submit." /></div>
                <div class="rg-span"><x-ds.textarea label="Impact assessment" name="impact_assessment" :value="$v('impact_assessment')" rows="3" maxlength="5000" hint="Who is affected and for how long. Needed to submit." /></div>
                <div class="rg-span"><x-ds.textarea label="How to undo it" name="backout_plan" :value="$v('backout_plan')" rows="3" maxlength="5000" hint="The steps that put things back if it fails. Needed to submit." /></div>
                <div class="rg-span"><x-ds.textarea label="How it will be tested" name="test_plan" :value="$v('test_plan')" rows="3" maxlength="5000" /></div>
                <x-ds.input label="Window starts" name="window_start" type="datetime-local" :value="old('window_start', $local($change?->window_start))" hint="In {{ $tz }} time. Needed to submit." />
                <x-ds.input label="Window ends" name="window_end" type="datetime-local" :value="old('window_end', $local($change?->window_end))" />
                <div class="rg-span"><x-ds.textarea label="Assets it touches" name="assets" :value="old('assets', $assets)" rows="3" maxlength="5000" hint="Asset numbers or barcodes, one per line. At least one is needed to submit." /></div>
                <x-ds.textarea label="Calls it answers" name="calls" :value="old('calls', $calls)" rows="2" maxlength="2000" hint="References such as CALL-000012." />
                <x-ds.textarea label="Problems it fixes" name="problems" :value="old('problems', $problems)" rows="2" maxlength="2000" hint="References such as PRB-000003." />
            </div>
            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">{{ $change ? 'Save' : 'Save as a draft' }}</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
