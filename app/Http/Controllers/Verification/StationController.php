<?php

declare(strict_types=1);

namespace App\Http\Controllers\Verification;

use App\Enums\AssetCondition;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;
use App\Models\VerificationPhoto;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Services\Verification\ProjectScope;
use App\Services\Verification\VerificationPhotos;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * The scan station and what it talks to: the page, the download of what to expect (paged, so a large register never has to fit one response), the batch
 * that takes results (online or replayed after being offline) and the photographs. Every action is the verifier's own and only for a running project they are assigned to.
 */
class StationController extends Controller
{
    public const PAGE = 1500;

    public function show(Request $request, VerificationProject $project, ProjectScope $scope): View
    {
        Gate::authorize('perform', $project);

        $locationIds = $scope->pickableLocationIds($project);

        return view('verification.station', [
            'project' => $project,
            'departments' => Department::query()->whereNull('archived_at')->when($project->department_id !== null, fn ($q) => $q->whereKey($project->department_id))->orderBy('name')->get(['id', 'name']),
            'locations' => Location::query()->whereIn('id', $locationIds)->whereNull('archived_at')->orderBy('name')->get()->mapWithKeys(fn (Location $l) => [$l->id => $l->path()])->sort()->all(),
            'conditions' => collect(AssetCondition::cases())->mapWithKeys(fn (AssetCondition $c) => [$c->value => $c->label()])->all(),
            'syncUrl' => route('verification.sync'), 'manifestUrl' => route('verification.manifest', $project), 'maxItems' => VerificationSync::MAX_ITEMS,
        ]);
    }

    /** What the device needs to work without a connection: the assets in scope (numbers and codes) and the places and people it may choose from. */
    public function manifest(Request $request, VerificationProject $project, ProjectScope $scope): JsonResponse
    {
        Gate::authorize('perform', $project);

        $after = max(0, (int) $request->query('after', 0));
        $rows = $scope->assets($project)->where('assets.id', '>', $after)->orderBy('assets.id')->limit(self::PAGE + 1)
            ->get(['assets.id', 'asset_number', 'barcode', 'rfid_tag', 'description', 'location_id', 'custodian_id', 'condition', 'department_id']);

        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);

        $payload = [
            'project' => $project->getKey(),
            'assets' => $rows->map(fn (Asset $a) => [
                'id' => $a->getKey(), 'n' => $a->asset_number, 'b' => $a->barcode, 'r' => $a->rfid_tag, 'd' => $a->description, 'l' => $a->location_id, 'c' => $a->custodian_id, 'k' => $a->condition->value, 'p' => $a->department_id,
            ])->values()->all(),
            'next' => $more ? $rows->last()->getKey() : null,
        ];

        if ($after === 0) {
            $payload['total'] = $scope->assets($project)->count();
            $payload['custodians'] = Custodian::query()->whereNull('archived_at')->orderBy('name')->limit(5000)->get(['id', 'name'])->map(fn (Custodian $c) => ['id' => $c->getKey(), 'name' => $c->name])->all();
            $payload['locations'] = Location::query()->whereIn('id', $scope->pickableLocationIds($project))->get()->map(fn (Location $l) => ['id' => $l->getKey(), 'path' => $l->path(), 'parent' => $l->parent_id])->values()->all();
        }

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    public function sync(Request $request, VerificationSync $sync): JsonResponse
    {
        $data = $request->validate(['device' => ['required', 'string', 'max:64'], 'items' => ['required', 'array', 'max:'.VerificationSync::MAX_ITEMS]]);

        return response()->json(['results' => $sync->submit($request->user(), $data['device'], array_values($data['items'])), 'at' => now()->toIso8601String()])->header('Cache-Control', 'no-store');
    }

    public function photo(Request $request, VerificationRecord $record, VerificationPhotos $photos): JsonResponse
    {
        abort_unless($record->verified_by === $request->user()->getKey(), 404);
        Gate::authorize('view', $record->project);

        // A photograph taken at the scan may arrive after the project closed (the connection came back late); it may not arrive once the results are approved.
        if ($record->project->isReviewed()) {
            return response()->json(['error' => 'The results of this project are approved, so nothing can be added.'], 422);
        }

        $request->validate(['photo' => ['required', 'file', 'max:8192']]);

        try {
            $stored = $photos->store($request->user(), $record, $request->file('photo'));
        } catch (VerificationRefused $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $stored->getKey(), 'url' => URL::temporarySignedRoute('verification.photos.show', now()->addMinutes(10), ['photo' => $stored->getKey()])], 201);
    }

    /** A photograph, only through a signed address that has not expired, and only for someone who may see the project. */
    public function image(Request $request, VerificationPhoto $photo, VerificationPhotos $photos): Response
    {
        abort_unless($request->hasValidSignature(), 403);
        Gate::authorize('view', $photo->record->project);

        $bytes = $photos->contents($photo);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'inline']);
    }
}
