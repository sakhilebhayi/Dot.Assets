<x-account-layout>
    <x-slot:title>Notices</x-slot:title>
    <x-slot:heading>Notices</x-slot:heading>
    <x-slot:lead>Which channels each kind of notice uses in this organisation, and whether they are arriving. A person can still turn their own e-mail off; a notice that needs them always reaches the app.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('operations.index')">Back to operations</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif

        <section class="rg-section" aria-labelledby="recent">
            <h2 id="recent">Failed in the last week</h2>
            @if ($failed->isEmpty())
                <x-ds.empty-state title="No failed notice" icon="check-circle">Every notice recorded in the last week reached the channel it was sent to.</x-ds.empty-state>
            @else
                <x-ds.table caption="Failed notices, newest first">
                    <x-slot:head><tr><th scope="col">When</th><th scope="col">Notice</th><th scope="col">Channel</th><th scope="col">Why</th></tr></x-slot:head>
                    @foreach ($failed as $f)<tr><td data-label="When" class="rg-code">{{ $f->created_at->format('j M H:i') }}</td><td data-label="Notice">{{ \App\Services\Notifications\NoticeCatalogue::describe($f->type) }}</td><td data-label="Channel">{{ $f->channel }}</td><td data-label="Why" class="rg-code">{{ $f->error }}</td></tr>@endforeach
                </x-ds.table>
            @endif
        </section>

        <section class="rg-section" aria-labelledby="rules">
            <h2 id="rules">Channels by kind of notice</h2>
            @if ($manage)<form method="POST" action="{{ route('operations.notifications.save') }}" class="rg-form">@csrf @method('PUT')@endif
            <x-ds.table caption="Which channels each kind of notice uses">
                <x-slot:head><tr><th scope="col">Notice</th><th scope="col">Category</th><th scope="col">In the app</th><th scope="col">By e-mail</th><th scope="col" class="is-num">Sent, 7 days</th><th scope="col" class="is-num">Failed</th></tr></x-slot:head>
                @foreach ($types as $type => [$category, $label])
                    @php($rule = $rules->get($type))
                    <tr>
                        <td data-label="Notice">{{ $label }}</td>
                        <td data-label="Category">{{ $category === 'alerts' ? 'Heads-up (e-mail is opt-in)' : 'Needs the person' }}</td>
                        <td data-label="In the app">@if ($manage)<x-ds.checkbox :name="'rules['.$type.'][in_app]'" :id="'in-'.$type" label="In the app" :aria-label="'In the app: '.$label" :checked="$rule?->in_app ?? true" />@else{{ ($rule?->in_app ?? true) ? 'On' : 'Off' }}@endif</td>
                        <td data-label="By e-mail">@if ($manage)<x-ds.checkbox :name="'rules['.$type.'][mail]'" :id="'mail-'.$type" label="By e-mail" :aria-label="'By e-mail: '.$label" :checked="$rule?->mail ?? true" />@else{{ ($rule?->mail ?? true) ? 'On' : 'Off' }}@endif</td>
                        <td data-label="Sent" class="is-num rg-code">{{ $counts->where('type', $type)->where('status', 'sent')->sum('n') }}</td>
                        <td data-label="Failed" class="is-num rg-code">{{ $counts->where('type', $type)->where('status', 'failed')->sum('n') }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            @if ($manage)<div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the rules</x-ds.button></div></form>@endif
        </section>
    </div>
</x-account-layout>
