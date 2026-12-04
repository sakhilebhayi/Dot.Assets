@php($tone = fn (string $s) => match ($s) { 'done' => 'pos', 'in_progress' => 'cau', 'cancelled' => 'neutral', default => 'neutral' })
<x-account-layout>
    <x-slot:title>Maintenance</x-slot:title>
    <x-slot:heading>Maintenance</x-slot:heading>
    <x-slot:lead>Planned upkeep and the work orders it makes. A plan's next date moves on by its interval when its work orders are made, so a late job does not push the next one back.</x-slot:lead>

    <div class="rg-page">
        @if (session('status'))<x-ds.alert tone="pos">{{ session('status') }}</x-ds.alert>@endif
        @error('maintenance')<x-ds.alert tone="crit" title="That did not work">{{ $message }}</x-ds.alert>@enderror

        <div class="cr-state" data-state="{{ $overdue > 0 ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">{{ $overdue === 0 ? 'No work order is overdue.' : $overdue.' work '.\Illuminate\Support\Str::plural('order', $overdue).' past '.($overdue === 1 ? 'its' : 'their').' due date.' }}</span>
        </div>

        <nav class="rg-tabs" aria-label="Which work">
            @foreach (['open' => 'Open', 'overdue' => 'Overdue', 'done' => 'Finished', 'all' => 'All', 'plans' => 'Plans'] as $key => $label)<a href="{{ route('maintenance.index', ['show' => $key]) }}" @if ($show === $key) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>

        @if ($show === 'plans')
            @if ($plans->isEmpty())
                <x-ds.empty-state title="No maintenance plan" icon="sliders">A plan says "do this to this asset, or to every asset of this category, every so many days". Make one below.</x-ds.empty-state>
            @else
                <x-ds.table caption="Maintenance plans">
                    <x-slot:head><tr><th scope="col">Plan</th><th scope="col">For</th><th scope="col" class="is-num">Every</th><th scope="col">Next due</th><th scope="col">Last done</th><th scope="col">State</th>@if ($manage)<th scope="col"><span class="ds-visually-hidden">Actions</span></th>@endif</tr></x-slot:head>
                    @foreach ($plans as $plan)
                        <tr>
                            <td data-label="Plan">{{ $plan->name }}</td>
                            <td data-label="For">{{ $plan->asset ? $plan->asset->asset_number.' '.$plan->asset->description : 'Every '.$plan->category?->name }}</td>
                            <td data-label="Every" class="is-num rg-code">{{ $plan->interval_days }} d</td>
                            <td data-label="Next due" class="rg-code">{{ $plan->next_due_on->format('j M Y') }}</td>
                            <td data-label="Last done" class="rg-code">{{ $plan->last_done_on?->format('j M Y') ?? 'Never' }}</td>
                            <td data-label="State"><x-ds.badge :tone="$plan->active ? 'pos' : 'neutral'">{{ $plan->active ? 'Running' : 'Paused' }}</x-ds.badge></td>
                            @if ($manage)<td data-label="Actions"><form method="POST" action="{{ route('maintenance.plans.toggle', $plan) }}">@csrf<x-ds.button type="submit" variant="quiet" :icon="$plan->active ? 'minus-circle' : 'check'">{{ $plan->active ? 'Pause' : 'Resume' }}</x-ds.button></form></td>@endif
                        </tr>
                    @endforeach
                </x-ds.table>
            @endif

            @if ($manage)
                <x-ds.panel title="Make a plan">
                    <form method="POST" action="{{ route('maintenance.plans.store') }}" class="rg-form">
                        @csrf
                        <div class="rg-grid">
                            <x-ds.input label="What is done" name="name" required maxlength="160" hint="For example: Service the generator." />
                            <x-ds.select label="For" name="target" :options="['asset' => 'One asset', 'category' => 'Every asset of a category']" :selected="old('target', 'asset')" />
                            <x-ds.input label="Asset number" name="asset_number" maxlength="40" hint="When the plan is for one asset." />
                            <x-ds.select label="Category" name="asset_category_id" :options="$categories->pluck('name', 'id')->all()" placeholder="Not used" :selected="old('asset_category_id')" hint="When the plan is for a category." />
                            <x-ds.input label="Every (days)" name="interval_days" type="number" required :value="old('interval_days', 90)" />
                            <x-ds.input label="First due" name="next_due_on" type="date" hint="Leave empty to start one interval from today." />
                        </div>
                        <x-ds.textarea label="Notes" name="notes" rows="2" />
                        <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Save the plan</x-ds.button></div>
                    </form>
                </x-ds.panel>
            @endif
        @else
            @if ($orders->isEmpty())
                <x-ds.empty-state title="No work order here" icon="sliders">Work orders are made by the plans on their due date, or raised by hand below.</x-ds.empty-state>
            @else
                <x-ds.table caption="Work orders">
                    <x-slot:head><tr><th scope="col">Work order</th><th scope="col">Asset</th><th scope="col">State</th><th scope="col">Due</th><th scope="col">Assigned to</th></tr></x-slot:head>
                    @foreach ($orders as $o)
                        @php($late = $o->isOpen() && $o->due_on->toDateString() < $today)
                        <tr>
                            <td data-label="Work order"><a href="{{ route('maintenance.show', $o) }}">{{ $o->reference }}</a><span class="rg-sub">{{ $o->title }}</span></td>
                            <td data-label="Asset">{{ $o->asset?->asset_number }} <span class="rg-sub">{{ $o->asset?->description }}</span></td>
                            <td data-label="State"><x-ds.badge :tone="$late ? 'crit' : $tone($o->status)">{{ $late ? 'Overdue' : \App\Models\WorkOrder::STATUSES[$o->status] }}</x-ds.badge></td>
                            <td data-label="Due" class="rg-code">{{ $o->due_on->format('j M Y') }}</td>
                            <td data-label="Assigned to">{{ $o->assignee?->name ?? 'Nobody yet' }}</td>
                        </tr>
                    @endforeach
                </x-ds.table>
                <x-ds.pagination :paginator="$orders" />
            @endif

            @if ($manage)
                <x-ds.panel title="Raise a work order">
                    <form method="POST" action="{{ route('maintenance.store') }}" class="rg-form">
                        @csrf
                        <div class="rg-grid">
                            <x-ds.input label="Asset number" name="asset_number" required maxlength="40" />
                            <x-ds.input label="What needs doing" name="title" required maxlength="160" />
                            <x-ds.input label="Due" name="due_on" type="date" required />
                            <x-ds.input label="Support call" name="call_reference" maxlength="20" hint="Optional, for example CALL-000012." />
                        </div>
                        <x-ds.textarea label="Notes" name="notes" rows="2" />
                        <div class="rg-form__buttons"><x-ds.button type="submit" icon="plus">Raise it</x-ds.button></div>
                    </form>
                </x-ds.panel>
            @endif
        @endif
    </div>
</x-account-layout>
