<x-account-layout>
    <x-slot:title>Overview</x-slot:title>
    <x-slot:heading>Overview</x-slot:heading>

    <div class="cr-page" style="padding-block: var(--s-4) var(--s-6);">
        <div class="cr-state" data-state="clear" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">Nothing is waiting for you.</span>
            <span class="cr-state__note">The register holds no assets yet.</span>
        </div>

        <section class="cr-bays" aria-label="Your workspace">
            <div class="cr-bay">
                <h2>{{ $team?->personal_team ? 'Workspace' : 'Company' }}</h2>
                <p class="cr-time">{{ $team?->name ?? 'No workspace yet' }}</p>
            </div>
            <div class="cr-bay">
                <h2>People</h2>
                <p><span class="cr-read">{{ $people }}</span> <span class="cr-read__unit">{{ \Illuminate\Support\Str::plural('person', $people) }} in this workspace</span></p>
            </div>
            <div class="cr-bay">
                <h2>Last sign-in through InfoDot</h2>
                <p class="cr-time">@if ($signedInAt)<time datetime="{{ $signedInAt->toIso8601String() }}">{{ $signedInAt->format('j M Y, H:i') }}</time>@else Not through InfoDot yet @endif</p>
            </div>
            <div class="cr-bay cr-bay--wide">
                <h2>Register</h2>
                <p>There is nothing to show yet. Assets, locations, verification and reconciliation arrive with the register, and this page will count them from the register itself.</p>
            </div>
        </section>
    </div>
</x-account-layout>
