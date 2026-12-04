<x-account-layout>
    <x-slot:title>Quarterly service reviews</x-slot:title>
    <x-slot:heading>Quarterly service reviews</x-slot:heading>
    <x-slot:lead>Each review counts the quarter's calls, breaches, incidents, problems and ratings once and fixes the figures. People then write what they mean, and an executive signs it off.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="layout-dashboard" :href="route('governance.index')">Governance</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        @if ($reviews->isEmpty())
            <x-ds.empty-state title="No review yet" icon="calendar">Once a quarter has ended you can generate its review from the support records.</x-ds.empty-state>
        @else
            <x-ds.table caption="Quarterly service reviews">
                <x-slot:head><tr><th scope="col">Review</th><th scope="col">Quarter</th><th scope="col">Version</th><th scope="col">State</th><th scope="col">Made by</th><th scope="col">Signed off by</th></tr></x-slot:head>
                @foreach ($reviews as $r)
                    <tr>
                        <td data-label="Review"><a href="{{ route('reviews.show', $r) }}">{{ $r->reference }}</a></td>
                        <td data-label="Quarter" class="rg-code">{{ $r->year }} Q{{ $r->quarter }}</td>
                        <td data-label="Version" class="rg-code">{{ $r->version }}</td>
                        <td data-label="State"><x-ds.badge :tone="$r->status->value === 'signed_off' ? 'pos' : 'neutral'">{{ $r->status->label() }}</x-ds.badge></td>
                        <td data-label="Made by">{{ $r->generator?->name }}</td>
                        <td data-label="Signed off by">{{ $r->signer?->name ?? 'Not yet' }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$reviews" />
        @endif

        @if ($canGenerate)
            <x-ds.panel title="Generate a review">
                <form method="POST" action="{{ route('reviews.store') }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.input label="Year" name="year" type="number" min="2020" max="2100" :value="old('year', $year)" required id="review-year" />
                        <x-ds.select label="Quarter" name="quarter" :options="[1 => 'Q1 (Jan to Mar)', 2 => 'Q2 (Apr to Jun)', 3 => 'Q3 (Jul to Sep)', 4 => 'Q4 (Oct to Dec)']" :value="old('quarter', $quarter)" id="review-quarter" />
                    </div>
                    <p class="ds-muted">A quarter can be reviewed once it has ended. Generating it again makes a new version until one is signed off.</p>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Generate it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
