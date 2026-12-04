<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Notifications\AssetsNotification;
use App\Support\CurrentOrganisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The token owner's own notices (title, one sentence and where to go), newest first, and marking one read. Nobody else's are reachable, and only those of the token's organisation. */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = AssetsNotification::inOrganisation($request->user()->notifications(), CurrentOrganisation::id())->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($n) => ['id' => $n->id, 'type' => $n->data['type'] ?? null, 'title' => $n->data['title'] ?? null, 'message' => $n->data['message'] ?? null, 'url' => $n->data['url'] ?? null, 'read_at' => $n->read_at?->toAtomString(), 'created_at' => $n->created_at?->toAtomString()])->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $notice = AssetsNotification::inOrganisation($request->user()->notifications(), CurrentOrganisation::id())->whereKey($id)->first() ?? abort(404);
        $notice->markAsRead();

        return response()->json(['data' => ['id' => $notice->id, 'read_at' => $notice->fresh()->read_at?->toAtomString()]]);
    }
}
