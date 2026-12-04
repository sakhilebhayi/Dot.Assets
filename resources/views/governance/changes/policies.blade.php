<x-account-layout>
    <x-slot:title>Who approves changes</x-slot:title>
    <x-slot:heading>Who approves changes</x-slot:heading>
    <x-slot:lead>For each type of change, how many different people must approve it and which roles they come from. The person who asked for a change never decides it.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('changes.index')">Back to the changes</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('governance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
        @foreach ($policies as $p)
            <x-ds.panel :title="$p->type->label().' changes'">
                <form method="POST" action="{{ route('changes.policies.update', $p) }}" class="rg-form">
                    @csrf @method('PUT')
                    <x-ds.input label="Approvals needed" name="approvals_required" type="number" min="0" max="5" :value="old('approvals_required', $p->approvals_required)" id="approvals-{{ $p->id }}" hint="0 means the change is approved the moment it is submitted." />
                    <fieldset>
                        <legend>Roles that may approve</legend>
                        <div class="rg-grid">
                            @foreach ($roles as $role)
                                <x-ds.checkbox :label="$role->label()" name="roles[]" :value="$role->value" :id="'role-'.$p->id.'-'.$role->value" :checked="in_array($role->value, $p->approver_roles, true)" />
                            @endforeach
                        </div>
                    </fieldset>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endforeach
    </div>
</x-account-layout>
