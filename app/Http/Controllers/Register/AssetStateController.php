<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Enums\AssetLifecycle;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Services\Register\AssetChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Lifecycle moves, archive and restore: the three things done to an asset that are not an edit of its fields. */
class AssetStateController extends Controller
{
    public function __construct(private readonly AssetChanges $changes) {}

    public function transition(Request $request, Asset $asset): RedirectResponse
    {
        Gate::authorize('transition', $asset);

        $data = $request->validate([
            'to' => ['required', Rule::enum(AssetLifecycle::class)],
            'reason' => ['required', 'string', 'max:500'],
            'write_off' => ['nullable', 'boolean'],
        ]);

        $approval = $this->changes->transition($request->user(), $asset, AssetLifecycle::from($data['to']), $data['reason'], (bool) ($data['write_off'] ?? false));

        return redirect()->route('assets.show', $asset)->with('status', $approval === null ? 'The asset has moved.' : 'Requested. It moves when someone else approves it.');
    }

    public function archive(Request $request, Asset $asset): RedirectResponse
    {
        Gate::authorize('archive', $asset);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->changes->archive($request->user(), $asset, $data['reason']);

        return redirect()->route('assets.show', $asset)->with('status', 'The asset is archived.');
    }

    public function restore(Request $request, Asset $asset): RedirectResponse
    {
        Gate::authorize('archive', $asset);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->changes->restore($request->user(), $asset, $data['reason']);

        return redirect()->route('assets.show', $asset)->with('status', 'The asset is restored.');
    }
}
