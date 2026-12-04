<x-account-layout>
    <x-slot:title>Your notices</x-slot:title>
    <x-slot:heading>Your notices</x-slot:heading>
    <x-slot:lead>What Dot.Assets has told you, and how you want to be told. Anything that needs you always shows here, whatever you choose for e-mail.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif

        <section class="rg-section" aria-labelledby="recent">
            <h2 id="recent">Recent</h2>
            @if ($notices->isEmpty())
                <x-ds.empty-state title="Nothing yet" icon="bell">When something needs you, or a heads-up you asked for arrives, it appears here.</x-ds.empty-state>
            @else
                <ul class="rg-history">
                    @foreach ($notices as $n)<li>@if (! $n->read_at)<x-ds.badge tone="cau">New</x-ds.badge> @endif<a href="{{ $n->data['url'] ?? route('dashboard') }}">{{ $n->data['title'] ?? 'Notice' }}</a><span class="rg-sub">{{ $n->data['message'] ?? '' }} {{ $n->created_at->diffForHumans() }}</span></li>@endforeach
                </ul>
                @if ($unread > 0)<form method="POST" action="{{ route('account.notifications.read') }}">@csrf<x-ds.button type="submit" variant="quiet" icon="check">Mark all {{ $unread }} as read</x-ds.button></form>@endif
            @endif
        </section>

        <section class="rg-section" aria-labelledby="choices">
            <h2 id="choices">How you are told</h2>
            <form method="POST" action="{{ route('account.notifications.update') }}" class="rg-form">
                @csrf @method('PUT')
                @foreach ($categories as $category)
                    @php($p = $preferences->get($category))
                    @php($alerts = $category === 'alerts')
                    <fieldset>
                        <legend>{{ \App\Services\Notifications\NoticeCatalogue::categoryLabel($category) }}</legend>
                        <x-ds.checkbox :name="'prefs['.$category.'][mail]'" :id="'mail-'.$category" label="E-mail me" :checked="$p?->mail ?? ! $alerts" :hint="$alerts ? 'Off until you switch it on.' : 'On unless you switch it off. It always shows here as well.'" />
                        @if ($alerts)
                            <x-ds.checkbox :name="'prefs['.$category.'][in_app]'" id="app-alerts" label="Show them here" :checked="$p?->in_app ?? true" />
                            <x-ds.select label="E-mail them" :name="'prefs['.$category.'][digest]'" id="digest-alerts" :options="['off' => 'One by one', 'daily' => 'In one digest a day']" :selected="$p?->digest ?? 'off'" />
                            <div class="rg-grid">
                                <x-ds.input label="Quiet from" :name="'prefs['.$category.'][quiet_from]'" id="quiet-from" type="time" :value="$p?->quiet_from" hint="No heads-up e-mail between these times (organisation time). Leave both empty for none." />
                                <x-ds.input label="Quiet until" :name="'prefs['.$category.'][quiet_until]'" id="quiet-until" type="time" :value="$p?->quiet_until" />
                            </div>
                        @endif
                    </fieldset>
                @endforeach
                <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save my choices</x-ds.button></div>
            </form>
        </section>
    </div>
</x-account-layout>
