<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Api\OpenApi;
use Illuminate\Http\JsonResponse;

/** The OpenAPI description. It describes the API and holds no data, so it needs no token. */
class OpenApiController extends Controller
{
    public function __invoke(OpenApi $openApi): JsonResponse
    {
        return response()->json($openApi->build())->header('X-API-Version', '1');
    }
}
