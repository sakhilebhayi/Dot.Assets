<?php

use App\Http\Controllers\Api\V1\AssetWriteController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ResourceController;
use App\Services\Api\ApiResources;
use Illuminate\Support\Facades\Route;

// The REST API, version 1 (spec section 31). Every route has exactly one door, `api.gate:<permission>` (token, organisation, the token's and the owner's permission),
// is rate limited per token, and leaves a line in the API log. tests/Feature/Api/ApiDoorsTest.php pins the doors in a golden file.
Route::prefix('v1')->name('api.v1.')->middleware('throttle:assets-api-ip')->group(function () {
    Route::get('openapi.json', OpenApiController::class)->name('openapi');

    Route::middleware(['auth:sanctum', 'throttle:assets-api'])->group(function () {
        Route::get('me', MeController::class)->middleware('api.gate:token')->name('me');

        foreach (ApiResources::all() as $key => $definition) {
            Route::middleware('api.gate:'.$definition['permission']->value)->group(function () use ($key) {
                Route::get($key, [ResourceController::class, 'index'])->defaults('resource', $key)->name($key.'.index');
                Route::get($key.'/{id}', [ResourceController::class, 'show'])->whereNumber('id')->defaults('resource', $key)->name($key.'.show');
            });
        }

        Route::middleware(['api.gate:assets.create', 'throttle:assets-api-write'])->post('assets', [AssetWriteController::class, 'store'])->name('assets.store');
        Route::middleware(['api.gate:assets.update', 'throttle:assets-api-write'])->put('assets/{asset}', [AssetWriteController::class, 'update'])->whereNumber('asset')->name('assets.update');

        Route::middleware('api.gate:reports.view')->group(function () {
            Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('reports/{key}', [ReportController::class, 'show'])->where('key', '[a-z0-9_-]+')->name('reports.show');
        });

        Route::middleware('api.gate:integrations.tokens')->group(function () {
            Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');
        });
    });
});
