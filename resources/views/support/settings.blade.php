<x-account-layout>
    <x-slot:title>Support hours and targets</x-slot:title>
    <x-slot:heading>Support hours and targets</x-slot:heading>
    <x-slot:lead>The hours the desk works, the days it is closed and the response and fix targets. Changes apply to calls logged from now on; open calls keep the targets they were given.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('support.monitor')">Back to the service levels</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif

        <section class="rg-section" aria-labelledby="hours">
            <h2 id="hours">Support hours</h2>
            <form method="POST" action="{{ route('support.settings.hours') }}" class="rg-form">
                @csrf @method('PUT')
                <fieldset>
                    <legend>Working days</legend>
                    <div class="sp-days">@foreach ($days as $n => $name)<x-ds.checkbox name="days[]" :id="'day-'.$n" :value="$n" :label="$name" :checked="in_array($n, $calendar->days(), true)" />@endforeach</div>
                    @error('days')<p class="ds-field__error">{{ $message }}</p>@enderror
                </fieldset>
                <div class="rg-grid">
                    <x-ds.input label="Opens" name="opens" type="time" :value="old('opens', $calendar->opens)" required />
                    <x-ds.input label="Closes" name="closes" type="time" :value="old('closes', $calendar->closes)" required />
                    <x-ds.input label="Time zone" name="timezone" :value="old('timezone', $calendar->timezone)" required hint="For example Africa/Johannesburg." />
                </div>
                <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save the hours</x-ds.button></div>
            </form>
        </section>

        <section class="rg-section" aria-labelledby="holidays">
            <h2 id="holidays">Days the desk is closed</h2>
            @if ($unconfirmed > 0)<x-ds.alert tone="cau" title="{{ $unconfirmed }} {{ \Illuminate\Support\Str::plural('date', $unconfirmed) }} not yet checked">The public holidays for 2026 and 2027 were filled in from the Public Holidays Act. Check them (and add any extra closure days) and mark each as checked.</x-ds.alert>@endif
            <x-ds.table caption="Days the desk is closed">
                <x-slot:head><tr><th scope="col">Date</th><th scope="col">Name</th><th scope="col">State</th><th scope="col"><span class="ds-visually-hidden">Actions</span></th></tr></x-slot:head>
                @foreach ($holidays as $h)
                    <tr>
                        <td data-label="Date" class="rg-code">{{ $h->on_date->format('D j M Y') }}</td>
                        <td data-label="Name">{{ $h->name }}</td>
                        <td data-label="State"><x-ds.badge :tone="$h->confirmed ? 'pos' : 'cau'">{{ $h->confirmed ? 'Checked' : 'Needs checking' }}</x-ds.badge></td>
                        <td data-label="Actions">
                            <div class="sp-inline">
                                @unless ($h->confirmed)<form method="POST" action="{{ route('support.settings.holidays.confirm', $h) }}">@csrf<x-ds.button type="submit" variant="quiet" icon="check">Mark as checked</x-ds.button></form>@endunless
                                <form method="POST" action="{{ route('support.settings.holidays.destroy', $h) }}">@csrf @method('DELETE')<x-ds.button type="submit" variant="quiet" icon="trash">Remove</x-ds.button></form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-ds.table>
            <form method="POST" action="{{ route('support.settings.holidays.store') }}" class="rg-form">
                @csrf
                <div class="sp-inline">
                    <x-ds.input label="Date" name="on_date" type="date" required />
                    <x-ds.input label="Name" name="name" required maxlength="100" />
                    <x-ds.button type="submit" icon="plus">Add a closed day</x-ds.button>
                </div>
            </form>
        </section>

        @foreach ($policies as $policy)
            <section class="rg-section" aria-labelledby="policy-{{ $policy->id }}">
                <h2 id="policy-{{ $policy->id }}">{{ $policy->name }}</h2>
                <p class="rg-summary">{{ $policy->for_executives ? 'Used for calls logged by people who hold the Executive role.' : 'Used for every other call.' }} Times are in working minutes.</p>
                <form method="POST" action="{{ route('support.settings.policies.update', $policy) }}" class="rg-form">
                    @csrf @method('PUT')
                    <div class="sp-targets">
                        @foreach ($priorities as $p)
                            @php($t = $policy->target($p))
                            <div class="sp-targets__row">
                                <strong>{{ $p->label() }}</strong>
                                <x-ds.input label="Respond within (minutes)" :name="'response['.$p->value.']'" :id="'r-'.$policy->id.'-'.$p->value" type="number" min="1" :value="old('response.'.$p->value, $t?->response_minutes)" required />
                                <x-ds.input label="Fix within (minutes)" :name="'resolution['.$p->value.']'" :id="'f-'.$policy->id.'-'.$p->value" type="number" min="1" :value="old('resolution.'.$p->value, $t?->resolution_minutes)" required />
                            </div>
                        @endforeach
                    </div>
                    <div class="rg-grid">
                        <x-ds.input label="Share of calls that must meet the targets (%)" :name="'achievement_percent'" :id="'a-'.$policy->id" type="number" min="1" max="100" :value="old('achievement_percent', $policy->achievement_percent)" required />
                        <x-ds.input label="Warn when this share of the time has passed (%)" :name="'warning_percent'" :id="'w-'.$policy->id" type="number" min="1" max="99" :value="old('warning_percent', $policy->warning_percent)" required />
                    </div>
                    <x-ds.checkbox name="continuous" :id="'c-'.$policy->id" value="1" label="Count every hour of every day, not only support hours" :checked="$policy->continuous" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save {{ $policy->name }}</x-ds.button></div>
                </form>
            </section>
        @endforeach
    </div>
</x-account-layout>
