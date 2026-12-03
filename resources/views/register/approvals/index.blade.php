@php($tz = config('app.timezone'))
<x-account-layout>
    <x-slot:title>Approvals</x-slot:title>
    <x-slot:heading>Approvals</x-slot:heading>
    <x-slot:lead>Changes that wait for a second person. Nobody decides a request they made themselves.</x-slot:lead>

    <div class="rg-page">
        <nav class="ds-subnav" aria-label="Request state">
            @foreach (\App\Enums\ApprovalStatus::cases() as $s)
                <a href="{{ route('approvals.index', ['status' => $s->value]) }}" @if ($status === $s) aria-current="page" @endif>{{ $s->label() }}</a>
            @endforeach
        </nav>

        @error('decision')<x-ds.alert tone="crit">{{ $message }}</x-ds.alert>@enderror

        @if ($requests->isEmpty())
            <x-ds.empty-state title="{{ $status->value === 'pending' ? 'Nothing is waiting for approval' : 'No '.$status->value.' requests' }}" icon="check-circle">
                {{ $status->value === 'pending' ? 'When someone registers an asset, or asks to change a value, move or retire one, the request appears here.' : 'Requests appear here once they have been decided.' }}
            </x-ds.empty-state>
        @else
            <x-ds.table caption="{{ $status->label() }} requests">
                <x-slot:head>
                    <tr><th scope="col">Asset</th><th scope="col">Request</th><th scope="col">Asked by</th><th scope="col">When</th><th scope="col">{{ $status->value === 'pending' ? 'Decision' : 'Decided' }}</th></tr>
                </x-slot:head>
                @foreach ($requests as $r)
                    <tr>
                        <td data-label="Asset"><a class="rg-code" href="{{ route('assets.show', $r->asset_id) }}">{{ $r->asset?->asset_number }}</a><span class="rg-sub">{{ $r->asset?->description }}</span></td>
                        <td data-label="Request">
                            <strong>{{ $r->kind->label() }}</strong>
                            @foreach (($r->payload['fields'] ?? []) as $field => $value)
                                <span class="rg-sub">@include('register.partials.change-line', ['field' => $field, 'previous' => null, 'new' => (string) $value, 'names' => $names])</span>
                            @endforeach
                            <span class="rg-sub">Why: {{ $r->reason }}</span>
                        </td>
                        <td data-label="Asked by">{{ $r->proposer?->name ?? 'Unknown' }}</td>
                        <td data-label="When"><time datetime="{{ $r->created_at->toIso8601String() }}">{{ $r->created_at->setTimezone($tz)->format('j M Y, H:i') }}</time></td>
                        <td data-label="Decision">
                            @if ($r->isPending())
                                @if ($decidable[$r->id] ?? false)
                                    <form method="POST" action="{{ route('approvals.decide', $r) }}" class="rg-decide">
                                        @csrf
                                        <x-ds.input label="Note" name="note" :id="'note-'.$r->id" :value="null" hint="Required when you reject." />
                                        <div class="rg-decide__buttons">
                                            <x-ds.button type="submit" size="sm" name="decision" value="approve" icon="check">Approve</x-ds.button>
                                            <x-ds.button type="submit" size="sm" variant="danger" name="decision" value="reject" icon="x-circle">Reject</x-ds.button>
                                        </div>
                                    </form>
                                @elseif ($r->proposed_by === auth()->id())
                                    <span class="ds-muted">Waiting for someone else.</span>
                                @else
                                    <span class="ds-muted">You cannot decide this one.</span>
                                @endif
                            @else
                                {{ $r->status->label() }} by {{ $r->decider?->name ?? 'unknown' }}@if ($r->decision_note)<span class="rg-sub">{{ $r->decision_note }}</span>@endif
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ds.table>
            <x-ds.pagination :paginator="$requests" />
        @endif
    </div>
</x-account-layout>
