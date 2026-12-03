@php($tone = match ($asset->lifecycle->value) { 'in_service' => 'pos', 'under_maintenance' => 'cau', 'retired', 'disposed' => 'neutral', default => 'info' })
<span class="rg-badges">
    <x-ds.badge :tone="$tone">{{ $asset->lifecycle->label() }}</x-ds.badge>
    @if ($asset->pending_approval)<x-ds.badge tone="cau" icon="hourglass">Awaiting approval</x-ds.badge>@endif
    @if ($asset->isArchived())<x-ds.badge tone="neutral" icon="ban">Archived</x-ds.badge>@endif
</span>
