<x-account-layout>
    <x-slot:title>Overview</x-slot:title>
    <x-slot:heading>Overview</x-slot:heading>

    <div class="cr-page" style="padding-block: var(--s-4) var(--s-6);">
        @php($waiting = $register['forDecision'] ?? 0)
        <div class="cr-state" data-state="{{ $waiting > 0 ? 'attention' : 'clear' }}" role="status">
            <span class="cr-state__lamp" aria-hidden="true"></span>
            <span class="cr-state__text">
                @if ($waiting > 0) {{ $waiting }} {{ \Illuminate\Support\Str::plural('request', $waiting) }} wait for your decision.
                @elseif ($register === null && ! $hasRole && $team && ! $team->personal_team) You have no role in this register yet.
                @else Nothing is waiting for you.@endif
            </span>
            <span class="cr-state__note">
                @if ($register !== null) {{ number_format($register['assets']) }} {{ \Illuminate\Support\Str::plural('asset', $register['assets']) }} in the register.
                @elseif ($team && ! $team->personal_team && ! $hasRole) Ask a System Administrator of your company to give you one.
                @elseif ($team && ! $team->personal_team) The register is not open to your role.
                @else Switch to a company to work in its register.@endif
            </span>
        </div>

        <section class="cr-bays" aria-label="Your workspace">
            <div class="cr-bay">
                <h2>{{ $team?->personal_team ? 'Workspace' : 'Company' }}</h2>
                <p class="cr-time">{{ $team?->name ?? 'No workspace yet' }}</p>
            </div>
            @if ($people !== null)
                <div class="cr-bay">
                    <h2>People</h2>
                    <p><span class="cr-read">{{ $people }}</span> <span class="cr-read__unit">{{ \Illuminate\Support\Str::plural('person', $people) }} in this workspace</span></p>
                </div>
            @endif
            <div class="cr-bay">
                <h2>Last sign-in through InfoDot</h2>
                <p class="cr-time">@if ($signedInAt)<time datetime="{{ $signedInAt->toIso8601String() }}">{{ $signedInAt->format('j M Y, H:i') }}</time>@else Not through InfoDot yet @endif</p>
            </div>
            @if ($register !== null)
                <div class="cr-bay">
                    <h2>Assets</h2>
                    <p><span class="cr-read">{{ number_format($register['assets']) }}</span> <span class="cr-read__unit">approved and in your scope</span></p>
                    @can('viewAny', \App\Models\Asset::class)<p><a href="{{ route('assets.index') }}">Open the register</a></p>@endcan
                </div>
                <div class="cr-bay">
                    <h2>For your decision</h2>
                    <p><span class="cr-read">{{ number_format($register['forDecision']) }}</span> <span class="cr-read__unit">{{ \Illuminate\Support\Str::plural('request', $register['forDecision']) }}</span></p>
                    <p><a href="{{ route('approvals.index') }}">Open approvals</a>@if ($register['mine'] > 0) . You are waiting on {{ $register['mine'] }} of your own.@endif</p>
                </div>
            @else
                <div class="cr-bay cr-bay--wide">
                    <h2>Register</h2>
                    <p>{{ $team && ! $team->personal_team ? 'You can sign in, but a role is needed before the register shows you anything. A System Administrator of the company gives it from the Access page.' : 'The register belongs to a company. Switch to your company from the account menu.' }}</p>
                </div>
            @endif
        </section>
    </div>
</x-account-layout>
