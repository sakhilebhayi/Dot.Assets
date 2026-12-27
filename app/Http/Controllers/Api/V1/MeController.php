<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who the token is: its name, what it may do and when it stops working (never the token itself). Open to any valid token. */
class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        return response()->json(['data' => ['name' => $token->name, 'permissions' => $token->abilities, 'expires_at' => $token->expires_at?->toAtomString(), 'user' => ['id' => $request->user()->getKey(), 'name' => $request->user()->name]]]);
    }
}
