@php
    $tz = config('app.timezone');
    $money = fn ($c) => \App\Support\Cents::format((int) $c);
    $tone = ['requested' => 'info', 'asset_approved' => 'info', 'approved' => 'info', 'completed' => 'pos', 'rejected' => 'crit', 'cancelled' => 'neutral'][$disposal->status->value];
@endphp
<x-account-layout>
    <x-slot:title>{{ $disposal->reference }}</x-slot:title>
    <x-slot:heading>{{ $disposal->reference }}</x-slot:heading>
    <x-slot:lead>{{ $disposal->method->label() }} of {{ $disposal->asset?->asset_number }}, {{ $disposal->asset?->description }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('disposals.index')">Back to the disposals</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('disposal')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $disposal->status->isOpen() ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $disposal->status->label() }}.@if ($disposal->status === \App\Enums\DisposalStatus::Approved) It can be carried out now.@endif</span>
        </div>

        <dl class="rg-facts">
            <div><dt>Asset</dt><dd>@if ($disposal->asset)<a href="{{ route('assets.show', $disposal->asset) }}">{{ $disposal->asset->asset_number }}</a>@endif</dd></div>
            <div><dt>Method</dt><dd>{{ $disposal->method->label() }}@if ($disposal->write_off) (write-off)@endif</dd></div>
            <div><dt>Date</dt><dd class="is-num">{{ $disposal->disposal_on->format('j M Y') }}</dd></div>
            <div><dt>Proceeds</dt><dd class="is-num">{{ $money($disposal->proceeds_cents) }}</dd></div>
            @if ($disposal->recipient)<div><dt>Buyer or recipient</dt><dd>{{ $disposal->recipient }}</dd></div>@endif
            <div><dt>Why</dt><dd>{{ $disposal->reason }}</dd></div>
            <div><dt>Requested by</dt><dd>{{ $disposal->requester?->name }}</dd></div>
            @if ($disposal->asset_decided_by)<div><dt>Asset side</dt><dd>{{ $disposal->assetDecider?->name }}, {{ $disposal->asset_decided_at?->setTimezone($tz)->format('j M Y') }}@if ($disposal->asset_decision_note)<span class="rg-sub">{{ $disposal->asset_decision_note }}</span>@endif</dd></div>@endif
            @if ($disposal->finance_decided_by)<div><dt>Finance</dt><dd>{{ $disposal->financeDecider?->name }}, {{ $disposal->finance_decided_at?->setTimezone($tz)->format('j M Y') }}@if ($disposal->finance_decision_note)<span class="rg-sub">{{ $disposal->finance_decision_note }}</span>@endif</dd></div>@endif
            @if ($disposal->completed_at)
                <div><dt>Carried out</dt><dd>{{ $disposal->completer?->name }}, {{ $disposal->completed_at->setTimezone($tz)->format('j M Y, H:i') }}</dd></div>
                <div><dt>Carrying value</dt><dd class="is-num">{{ $money($disposal->carrying_value_cents) }}</dd></div>
                <div><dt>Gain or loss</dt><dd class="is-num">{{ ($disposal->gain_loss_cents < 0 ? '-' : '').$money(abs((int) $disposal->gain_loss_cents)) }}</dd></div>
            @endif
            @if ($disposal->exception)<div><dt>Reconciliation case</dt><dd><a href="{{ route('reconciliation.cases.show', $disposal->exception) }}">{{ $disposal->exception->reference() }}</a></dd></div>@endif
            @if ($disposal->close_note)<div><dt>Closed because</dt><dd>{{ $disposal->close_note }}</dd></div>@endif
        </dl>

        @foreach (['decideAsset' => ['disposals.decide-asset', 'Asset-side decision'], 'decideFinance' => ['disposals.decide-finance', 'Finance decision']] as $key => [$route, $title])
            @if ($can[$key])
                <x-ds.panel :title="$title">
                    <form method="POST" action="{{ route($route, $disposal) }}" class="rg-form">
                        @csrf
                        <x-ds.input label="Note" name="note" maxlength="500" :id="'note-'.$key" hint="Needed to reject it." />
                        <div class="rg-form__buttons">
                            <x-ds.button type="submit" name="decision" value="approve" icon="check">Approve</x-ds.button>
                            <x-ds.button type="submit" name="decision" value="reject" variant="quiet" icon="x-circle">Reject</x-ds.button>
                        </div>
                    </form>
                </x-ds.panel>
            @endif
        @endforeach

        @if ($can['complete'])
            <x-ds.panel title="Carry it out">
                <p>When the asset has really left, record it. The asset is then disposed of and the carrying value and the gain or loss are fixed.</p>
                <form method="POST" action="{{ route('disposals.complete', $disposal) }}" class="rg-form"><div class="rg-form__buttons">@csrf<x-ds.button type="submit" icon="check">It has been carried out</x-ds.button></div></form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="docs">
            <h2 id="docs">Supporting documents</h2>
            @if ($documents->isEmpty())
                <p class="ds-muted">None attached.</p>
            @else
                <ul class="rg-roles">@foreach ($documents as $doc)<li><a href="{{ route('disposals.documents.show', $doc) }}">{{ $doc->original_name }}</a> <span class="rg-sub">{{ number_format($doc->size_bytes / 1024, 0) }} KB, {{ $doc->uploader?->name }}</span></li>@endforeach</ul>
            @endif
            @if ($can['attach'])
                <form method="POST" action="{{ route('disposals.attach', $disposal) }}" enctype="multipart/form-data" class="rg-form">
                    @csrf
                    <x-ds.input label="Attach a document" name="document" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" hint="PDF, JPEG, PNG or WebP, up to 8 MB." />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="upload">Attach</x-ds.button></div>
                </form>
            @endif
        </section>

        @if ($can['cancel'])
            <x-ds.panel title="Cancel the disposal">
                <form method="POST" action="{{ route('disposals.cancel', $disposal) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why" name="note" required maxlength="500" :id="'cancel-note'" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="danger" icon="ban">Cancel it</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        <section class="rg-section" aria-labelledby="trail">
            <h2 id="trail">History</h2>
            @if ($history->isEmpty())
                <p class="ds-muted">Nothing has happened yet.</p>
            @else
                <ol class="rc-history">
                    @foreach ($history as $h)
                        <li><span class="rg-code">{{ \Illuminate\Support\Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->format('j M Y, H:i') }}</span> {{ $h->actor?->name ?? 'The system' }}: {{ str_replace(['_', '.'], ' ', str_replace('disposal.', '', $h->action)) }}@if ($h->reason), {{ $h->reason }}@endif</li>
                    @endforeach
                </ol>
            @endif
        </section>
    </div>
</x-account-layout>
