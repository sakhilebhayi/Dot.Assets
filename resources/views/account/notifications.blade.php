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
                    <fieldset class="rg-prefs">
                        <legend>{{ \App\Services\Notifications\NoticeCatalogue::categoryLabel($category) }}</legend>
                        <x-ds.checkbox :name="'prefs['.$category.'][mail]'" :id="'mail-'.$category" label="E-mail me" :checked="$p?->mail ?? ! $alerts" :hint="$alerts ? 'Off until you switch it on.' : 'On unless you switch it off. It always shows here as well.'" />
                        @if ($alerts)
                            <x-ds.checkbox :name="'prefs['.$category.'][in_app]'" id="app-alerts" label="Show them here" :checked="$p?->in_app ?? true" />
                            {{-- How the e-mail is sent only matters once e-mail is on: with it off (and where :has() is supported) the two controls fold away. They are still in the form, so nothing is lost. --}}
                            <div class="rg-prefs__when-mail">
                                <x-ds.select label="E-mail them" :name="'prefs['.$category.'][digest]'" id="digest-alerts" :options="['off' => 'One by one', 'daily' => 'In one digest a day']" :selected="$p?->digest ?? 'off'" />
                                <div class="rg-grid">
                                    <x-ds.input label="Quiet from" :name="'prefs['.$category.'][quiet_from]'" id="quiet-from" type="time" :value="$p?->quiet_from" />
                                    <x-ds.input label="Quiet until" :name="'prefs['.$category.'][quiet_until]'" id="quiet-until" type="time" :value="$p?->quiet_until" />
                                </div>
                                <p class="ds-muted">No heads-up e-mail between the two times (organisation time). What arrives meanwhile is kept and sent in one mail when they end. Fill in both, or leave both empty.</p>
                            </div>
                        @endif
                        @if ($smsAvailable && $smsRow?->confirmed_at)
                            <x-ds.checkbox :name="'prefs['.$category.'][sms]'" :id="'sms-'.$category" label="Text me the urgent ones" :checked="$p?->sms ?? false" :hint="'Only: '.implode(', ', array_map('lcfirst', $smsTypes)).'.'" />
                        @endif
                    </fieldset>
                @endforeach
                <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save my choices</x-ds.button></div>
            </form>
        </section>

        <section class="rg-section" aria-labelledby="sms">
            <h2 id="sms">Text messages</h2>
            @if (! $smsAvailable)
                <p>Text messages are not switched on for this platform.</p>
            @else
                <p>Urgent notices can be sent to your phone as a short text: only the title, never names or figures. Add a number and prove it is yours with a code, then choose above which groups of notices may text you.</p>
                @error('number')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
                @error('code')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
                @if ($smsRow?->confirmed_at)
                    <p>Your number {{ $smsRow->number }} is confirmed.</p>
                    <form method="POST" action="{{ route('account.sms.remove') }}" class="rg-form">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="trash">Remove my number</x-ds.button></form>
                @else
                    <form method="POST" action="{{ route('account.sms.start') }}" class="rg-form">@csrf
                        <x-ds.input label="Mobile number" name="number" id="sms-number" type="tel" autocomplete="tel" :value="$smsRow?->number" hint="With the country code, such as +27 82 123 4567, or 082 123 4567." :error="false" />
                        <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Send me a code</x-ds.button></div>
                    </form>
                    @if ($smsRow)
                        <form method="POST" action="{{ route('account.sms.confirm') }}" class="rg-form">@csrf
                            <x-ds.input label="The six-digit code" name="code" id="sms-code" inputmode="numeric" autocomplete="one-time-code" :error="false" />
                            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Confirm</x-ds.button></div>
                        </form>
                    @endif
                @endif
            @endif
        </section>
    </div>
</x-account-layout>
