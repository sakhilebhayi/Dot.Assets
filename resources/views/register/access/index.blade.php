<x-account-layout>
    <x-slot:title>Access</x-slot:title>
    <x-slot:heading>Access</x-slot:heading>
    <x-slot:lead>InfoDot decides who belongs to this company. Here you decide what each person may do in its register. Someone with no role can sign in and sees nothing.</x-slot:lead>

    <div class="rg-page">
        @if ($errors->any())<x-ds.alert tone="crit">{{ $errors->first() }}</x-ds.alert>@endif

        <x-ds.table caption="People in this company">
            <x-slot:head><tr><th scope="col">Person</th><th scope="col">Roles</th></tr></x-slot:head>
            @foreach ($people as $person)
                <tr>
                    <td data-label="Person">{{ $person->name }}<span class="rg-sub">{{ $person->email }}</span></td>
                    <td data-label="Roles">
                        @php($mine = $held->get($person->id, collect()))
                        @if ($mine->isEmpty())
                            <span class="ds-muted">No role: sees nothing in the register.</span>
                        @else
                            <ul class="rg-roles">
                                @foreach ($mine as $a)
                                    <li>
                                        <x-ds.badge tone="info">{{ $a->role->label() }}</x-ds.badge>
                                        @if ($a->department) <span>in {{ $a->department->name }}</span> @endif
                                        @if ($a->costCentre) <span>for cost centre {{ $a->costCentre->code }}</span> @endif
                                        @if ($canManage)
                                            <form method="POST" action="{{ route('access.destroy', $a->id) }}">
                                                @csrf @method('DELETE')
                                                <x-ds.button type="submit" size="sm" variant="quiet" icon="close">Take away<span class="ds-visually-hidden"> {{ $a->role->label() }} from {{ $person->name }}</span></x-ds.button>
                                            </form>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ds.table>

        @if ($canManage)
            <x-ds.panel title="Give a role">
                <form method="POST" action="{{ route('access.store') }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.select label="Person" name="user_id" required :options="['' => 'Choose a person'] + $people->mapWithKeys(fn ($p) => [$p->id => $p->name.' ('.$p->email.')'])->all()" />
                        <x-ds.select label="Role" name="role" required :options="['' => 'Choose a role'] + collect($roles)->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all()" />
                        <x-ds.select label="Department" name="department_id" :options="['' => 'The whole company'] + $departments" hint="Required for a department manager. Narrows any other role to one department." />
                        <x-ds.select label="Cost centre" name="cost_centre_id" :options="['' => 'The whole company'] + $costCentres" hint="Required for a cost centre manager. Narrows any other role to one cost centre." />
                    </div>
                    <div class="rg-actions"><x-ds.button type="submit" icon="shield-check">Give the role</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <x-ds.panel title="What each role can do">
            <x-ds.table caption="Roles and what they allow">
                <x-slot:head><tr><th scope="col">Role</th><th scope="col">Works inside</th><th scope="col">Can</th></tr></x-slot:head>
                @foreach ($roles as $role)
                    <tr>
                        <td data-label="Role">{{ $role->label() }}</td>
                        <td data-label="Works inside">{{ ['organisation' => 'The whole company', 'department' => 'One department', 'cost_centre' => 'One cost centre'][$role->scopeKind()] }}</td>
                        <td data-label="Can">{{ $role->permissions() === [] ? 'Nothing in the register yet (support arrives in a later phase).' : collect($role->permissions())->map(fn ($p) => $p->label())->implode('; ') }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
        </x-ds.panel>
    </div>
</x-account-layout>
