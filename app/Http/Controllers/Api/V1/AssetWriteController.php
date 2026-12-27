<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssetRequest;
use App\Models\Asset;
use App\Services\Access\AccessResolver;
use App\Services\Api\ApiResources;
use App\Services\Register\AssetChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The only writes the API has: register an asset and change one. Both go through AssetChanges exactly as the screens do, with the same validation, the same
 * policy and the same approvals: a new asset waits for a second person, and a change to a department, cost centre, location, custodian or a financial value
 * becomes an approval request instead of being applied. The audit entry says the source was "api".
 */
class AssetWriteController extends Controller
{
    public function __construct(private readonly AssetChanges $changes, private readonly ApiResources $resources, private readonly AccessResolver $access) {}

    public function store(AssetRequest $request): JsonResponse
    {
        Gate::authorize('create', Asset::class);

        $asset = $this->changes->create($request->user(), $request->assetFields() + ['lifecycle' => $request->input('lifecycle')], 'api');

        return response()->json(['data' => $this->present($asset), 'meta' => ['approval' => 'pending', 'note' => 'A second person must approve a new asset before it is in use.']], 201);
    }

    /** The id is resolved here, after the token has put its organisation in place (route binding would run before it and find nothing). */
    public function update(AssetRequest $request, int $asset): JsonResponse
    {
        $asset = $this->access->limitAssets(Asset::query(), $request->user())->whereKey($asset)->firstOrFail();
        Gate::authorize('update', $asset);

        $result = $this->changes->update($request->user(), $asset, $request->assetFields(), $request->input('reason'), 'api');

        return response()->json(['data' => $this->present($asset->fresh()), 'meta' => ['applied' => array_keys($result['applied']), 'approval_requests' => $result['requests']->count()]]);
    }

    /** @return array<string, mixed> */
    private function present(Asset $asset): array
    {
        return $this->resources->present($asset, ApiResources::find('assets')['fields']);
    }
}
