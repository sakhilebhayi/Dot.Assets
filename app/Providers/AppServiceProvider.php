<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Models\PersonalAccessToken;
use App\Support\EssentialCron;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        EssentialCron::listen();

        // Outside production a relation read one row at a time (an N+1) is reported to the log, so it shows up in development and in the
        // suite. It is never thrown and never active in production.
        if (! $this->app->isProduction()) {
            Model::preventLazyLoading();
            Model::handleLazyLoadingViolationUsing(function ($model, string $relation): void {
                Log::warning('Lazy loading: '.get_class($model).'::'.$relation);
            });
        }

        // Livewire updates from a page in the signed-in area carry that page's entitlement check with them.
        // R-81: and, ahead of it, the follow of the person's companies (Livewire keeps the page's own order, where FollowBusinessContext is before the check).
        Livewire::addPersistentMiddleware([FollowBusinessContext::class, EnsureCompanyEntitled::class]);

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }
}
