@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Assess {{ $asset->asset_number }}</x-slot:title>
    <x-slot:heading>Assess {{ $asset->asset_number }}</x-slot:heading>
    <x-slot:lead>{{ $asset->description }}@if ($asset->location), {{ $asset->location->path() }}@endif</x-slot:lead>
    <x-slot:actions>
        <x-ds.button variant="quiet" icon="arrow-left" :href="route('assets.show', $asset)">The asset</x-ds.button>
        <x-ds.button variant="quiet" :href="route('conditions.index')">Condition</x-ds.button>
    </x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('condition')<x-ds.alert tone="crit" title="It was not recorded">{{ $message }}</x-ds.alert>@enderror

        <dl class="rg-facts">
            <div><dt>Recorded as</dt><dd>{{ $scale->label($asset->condition) }}</dd></div>
            <div><dt>Last assessed</dt><dd class="is-num">{{ $asset->last_assessed_on?->format('j M Y') ?? 'Never' }}</dd></div>
            <div><dt>Last verified</dt><dd class="is-num">{{ $asset->last_verified_at?->setTimezone($tz)->format('j M Y') ?? 'Never' }}</dd></div>
        </dl>

        <x-ds.panel title="What did you find?">
            <form method="POST" action="{{ route('conditions.store', $asset) }}" enctype="multipart/form-data" class="rg-form">
                @csrf
                <div class="rg-grid">
                    <x-ds.select label="Condition" name="condition" :options="$options" :selected="old('condition', $asset->condition->value)" required />
                    <x-ds.input label="Assessed on" name="assessed_on" type="date" :value="old('assessed_on', $today)" max="{{ $today }}" hint="An earlier date goes into the history and leaves the current condition alone if there is a newer assessment." />
                </div>
                <x-ds.textarea label="Notes" name="notes" rows="3" maxlength="500" :value="old('notes')" hint="What you saw. Kept with the change to the asset." />
                <x-ds.input label="Photographs" name="photos[]" id="photos" type="file" multiple accept="image/jpeg,image/png,image/webp" hint="Up to {{ $maxPhotos }}, JPEG, PNG or WebP. Location and device details are removed from them." />
                <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Record the assessment</x-ds.button></div>
            </form>
        </x-ds.panel>

        <section class="rg-section" aria-labelledby="hist">
            <h2 id="hist">History</h2>
            @if ($history->isEmpty())
                <p class="ds-muted">This asset has not been assessed yet.</p>
            @else
                <ol class="rc-history">
                    @foreach ($history as $h)
                        <li>
                            <span class="rg-code">{{ $h->assessed_on->format('j M Y') }}</span> {{ $h->assessor?->name }} found it <strong>{{ $h->grade ?: $scale->label($h->condition) }}</strong>@if ($h->grade) <span class="rg-sub">(counts as {{ mb_strtolower($scale->label($h->condition)) }})</span>@endif@if ($h->previous_condition), it was {{ $scale->label($h->previous_condition) }}@endif.
                            @if ($h->deteriorated)<x-ds.badge tone="cau">Dropped</x-ds.badge>@endif
                            @if ($h->notes)<span class="rg-sub">{{ $h->notes }}</span>@endif
                            @foreach ($h->photos as $photo)<a class="rg-sub" href="{{ route('conditions.photos.show', $photo) }}">Photograph {{ $loop->iteration }}</a>@endforeach
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
</x-account-layout>
