<?php

namespace App\Providers;

use App\Support\OperatorAlert;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Dot.Assets' own wiring that must NOT live in a routes file (a throttle or alias registered there breaks `route:cache`).
 */
class AssetsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A notice that fails every retry is an alert, not only a row in failed_jobs.
        Event::listen(JobFailed::class, function (JobFailed $event) {
            if (str_contains($event->job->resolveName(), 'SendQueuedNotifications')) {
                OperatorAlert::raise('A notice failed every retry', 'Queue job '.$event->job->getJobId().' on "'.$event->job->getQueue().'" gave up: '.class_basename($event->exception).'. See failed_jobs on the host.');
            }
        });

        // Reverse proxies in front of the app (TRUSTED_PROXIES); empty means none, so a forwarded header is never believed.
        if (($proxies = config('security.trusted_proxies', [])) !== []) {
            TrustProxies::at($proxies);
        }
    }
}
