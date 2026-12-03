<x-account-layout>
    <x-slot:title>Problems</x-slot:title>
    <x-slot:heading>Problems</x-slot:heading>
    <x-slot:lead>The cause behind incidents. A known error has its cause and a workaround written down, and the workaround is shown on every call linked to it.</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('support.index')">Back to the calls</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        <nav class="rg-tabs" aria-label="Which problems">
            @foreach (['open' => 'Open', 'known' => 'Known errors', 'finished' => 'Resolved or closed', 'all' => 'All'] as $key => $label)<a href="{{ route('problems.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>

        @if ($problems->isEmpty())
            <x-ds.empty-state title="No problem here" icon="flag">When several calls have the same cause, raise a problem and link them to it.</x-ds.empty-state>
        @else
            <x-ds.table caption="Problems">
                <x-slot:head><tr><th scope="col">Problem</th><th scope="col">State</th><th scope="col" class="is-num">Calls</th><th scope="col">Owner</th></tr></x-slot:head>
                @foreach ($problems as $p)
                    <tr>
                        <td data-label="Problem"><a href="{{ route('problems.show', $p) }}">{{ $p->reference }}</a><span class="rg-sub">{{ $p->title }}</span></td>
                        <td data-label="State"><x-ds.badge :tone="$p->isKnownError() ? 'cau' : ($p->status->isOpen() ? 'info' : 'pos')">{{ $p->status->label() }}</x-ds.badge></td>
                        <td data-label="Calls" class="is-num rg-code">{{ $p->calls_count }}</td>
                        <td data-label="Owner">{{ $p->owner?->name ?? 'Nobody' }}</td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$problems" />
        @endif

        @if ($canManage)
            <x-ds.panel title="Raise a problem">
                <form method="POST" action="{{ route('problems.store') }}" class="rg-form">
                    @csrf
                    @error('problem')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror
                    <div class="rg-grid">
                        <div class="rg-span"><x-ds.input label="Title" name="title" :value="old('title')" required maxlength="200" /></div>
                        <div class="rg-span"><x-ds.textarea label="What keeps going wrong" name="statement" :value="old('statement')" rows="3" required maxlength="5000" /></div>
                        <x-ds.input label="Incident calls it explains" name="calls" :value="old('calls')" hint="References such as CALL-000012, separated by commas." />
                        <x-ds.input label="Impact" name="impact" :value="old('impact')" maxlength="2000" />
                    </div>
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="flag">Raise it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif
    </div>
</x-account-layout>
