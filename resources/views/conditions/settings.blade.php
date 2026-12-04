<x-account-layout>
    <x-slot:title>Condition scale and schedule</x-slot:title>
    <x-slot:heading>Condition scale and schedule</x-slot:heading>
    <x-slot:lead>Which conditions this organisation uses and what it calls them, how big a drop is flagged, and how often assets are assessed and verified.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('conditions.index')">Condition</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('settings')<x-ds.alert tone="crit" title="It was not saved">{{ $message }}</x-ds.alert>@enderror

        <form method="POST" action="{{ route('conditions.settings.update') }}" class="rg-form">
            @csrf
            @method('PUT')
            <fieldset>
                <legend>The scale, best to worst</legend>
                <p class="rg-sub">Switch off the conditions you do not use and rename the ones you do. A condition that live assets still hold cannot be switched off.</p>
                <div class="rg-grid">
                    @foreach ($conditions as $c)
                        <div class="rg-scale">
                            <x-ds.checkbox name="enabled[]" :value="$c->value" :label="$c->label()" :id="'enabled-'.$c->value" :checked="$scale->enabled($c)" />
                            <x-ds.input label="Called" name="labels[{{ $c->value }}]" :id="'label-'.$c->value" maxlength="40" :value="$settings->condition_labels[$c->value] ?? ''" :placeholder="$c->label()" />
                        </div>
                    @endforeach
                </div>
            </fieldset>

            <fieldset>
                <legend>Your own grades</legend>
                <p class="rg-sub">A grade is a name of your own for one of the conditions above, for example "Serviceable" counting as Fair. Assessors can pick it; the register records the condition it counts as, and the assessment keeps the grade's name. Up to {{ \App\Services\Condition\ConditionScale::MAX_GRADES }}.</p>
                @php($grades = array_values($scale->grades()))
                <div class="rg-grid">
                    @for ($i = 0; $i < \App\Services\Condition\ConditionScale::MAX_GRADES; $i++)
                        <div class="rg-scale">
                            <x-ds.input label="Grade {{ $i + 1 }}" name="grades[{{ $i }}][label]" :id="'grade-label-'.$i" maxlength="40" :value="old('grades.'.$i.'.label', $grades[$i]['label'] ?? '')" />
                            <x-ds.select label="Counts as" name="grades[{{ $i }}][base]" :id="'grade-base-'.$i" placeholder="Not used" :options="$scale->all()" :selected="old('grades.'.$i.'.base', $grades[$i]['base'] ?? null)" />
                        </div>
                    @endfor
                </div>
            </fieldset>

            <fieldset>
                <legend>How often</legend>
                <div class="rg-grid">
                    <x-ds.input label="A drop of this many steps is flagged" name="deterioration_steps" type="number" min="0" max="8" required :value="old('deterioration_steps', $settings->deterioration_steps)" hint="0 switches the flag off." />
                    <x-ds.input label="Assess every (months), unless the category says otherwise" name="default_assessment_months" type="number" min="0" max="120" required :value="old('default_assessment_months', $settings->default_assessment_months)" hint="0 means assets are not assessed on a schedule." />
                    <x-ds.input label="A verification is stale after (months)" name="stale_verification_months" type="number" min="1" max="120" required :value="old('stale_verification_months', $settings->stale_verification_months)" hint="Used by the data-quality check." />
                </div>
            </fieldset>

            <fieldset>
                <legend>Categories</legend>
                <p class="rg-sub">Leave empty to use the number above; 0 means that category is not assessed on a schedule.</p>
                @if ($categories->isEmpty())
                    <p class="ds-muted">There are no categories yet.</p>
                @else
                    <div class="rg-grid">
                        @foreach ($categories as $category)
                            <x-ds.input label="{{ $category->name }} (months)" name="category_months[{{ $category->id }}]" :id="'cat-'.$category->id" type="number" min="0" max="120" :value="old('category_months.'.$category->id, $category->assessment_interval_months)" />
                        @endforeach
                    </div>
                @endif
            </fieldset>

            <fieldset>
                <legend>Disposals</legend>
                <x-ds.checkbox name="disposal_needs_finance" value="1" label="A disposal also needs finance to approve it" id="needs-finance" :checked="(bool) old('disposal_needs_finance', $settings->disposal_needs_finance)" hint="Three different people: the one who asks, the asset side, and finance." />
            </fieldset>

            <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
        </form>
    </div>
</x-account-layout>
