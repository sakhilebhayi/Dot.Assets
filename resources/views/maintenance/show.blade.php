<x-account-layout>
    <x-slot:title>{{ $order->reference }}</x-slot:title>
    <x-slot:heading>{{ $order->reference }}: {{ $order->title }}</x-slot:heading>
    <x-slot:lead>{{ $order->asset?->asset_number }} {{ $order->asset?->description }}</x-slot:lead>
    <x-slot:actions><x-ds.button variant="quiet" icon="arrow-left" :href="route('maintenance.index')">Back to maintenance</x-ds.button></x-slot:actions>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('maintenance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <dl class="sp-readouts">
            <div><dt>State</dt><dd>{{ \App\Models\WorkOrder::STATUSES[$order->status] }}</dd></div>
            <div><dt>Due</dt><dd>{{ $order->due_on->format('j M Y') }}</dd></div>
            <div><dt>Assigned to</dt><dd>{{ $order->assignee?->name ?? 'Nobody yet' }}</dd></div>
            @if ($order->plan)<div><dt>From the plan</dt><dd>{{ $order->plan->name }}</dd></div>@endif
            @if ($call)<div><dt>For the call</dt><dd><a href="{{ route('support.show', $call) }}">{{ $call->reference }}</a></dd></div>@endif
            @if ($order->completed_on)<div><dt>Finished</dt><dd>{{ $order->completed_on->format('j M Y') }}</dd></div>@endif
            @if ($cost)<div><dt>Cost</dt><dd>{{ $cost }}</dd></div>@endif
        </dl>
        @if ($order->notes)<p class="rg-summary">{{ $order->notes }}</p>@endif

        @if ($canWork)
            <x-ds.panel title="Do the work">
                <div class="sp-inline">
                    @if ($order->status === 'open')
                        <form method="POST" action="{{ route('maintenance.start', $order) }}">@csrf<x-ds.button type="submit" icon="arrow-right">Start it</x-ds.button></form>
                    @endif
                </div>
                <form method="POST" action="{{ route('maintenance.complete', $order) }}" class="rg-form">
                    @csrf
                    <div class="rg-grid">
                        <x-ds.input label="Finished on" name="completed_on" type="date" :value="old('completed_on', now()->toDateString())" />
                        <x-ds.input label="Cost" name="cost" hint="Leave empty if there was none." :value="old('cost')" />
                    </div>
                    <x-ds.textarea label="What was done" name="notes" rows="3" :value="old('notes')" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Mark it done</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($canManage && $order->isOpen())
            <x-ds.panel title="Plan it">
                <form method="POST" action="{{ route('maintenance.assign', $order) }}" class="rg-form">
                    @csrf
                    <x-ds.select label="Give it to" name="assigned_to" :options="$workers->pluck('name', 'id')->all()" placeholder="Nobody" :selected="$order->assigned_to" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" icon="check">Save</x-ds.button></div>
                </form>
                <form method="POST" action="{{ route('maintenance.cancel', $order) }}" class="rg-form">
                    @csrf
                    <x-ds.input label="Why cancel it" name="reason" required maxlength="500" />
                    <div class="rg-form__buttons"><x-ds.button type="submit" variant="quiet" icon="trash">Cancel the work order</x-ds.button></div>
                </form>
            </x-ds.panel>
        @endif

        @if ($history->isNotEmpty())
            <section class="rg-section" aria-labelledby="history">
                <h2 id="history">History</h2>
                <ul class="rg-history">@foreach ($history as $h)<li>{{ str_replace(['maintenance.work_order_', 'maintenance.plan_', '_'], ['Work order ', 'Plan ', ' '], $h->action) }}<span class="rg-sub">{{ \Carbon\CarbonImmutable::parse($h->created_at)->format('j M Y H:i') }} UTC{{ $h->reason ? ", ".$h->reason : "" }}</span></li>@endforeach</ul>
            </section>
        @endif
    </div>
</x-account-layout>
