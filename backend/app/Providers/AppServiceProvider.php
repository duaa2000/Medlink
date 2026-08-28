<?php

namespace App\Providers;

use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Listeners\Realtime\PublishSessionLifecycleChanged;
use App\Listeners\Realtime\PublishSessionQueueRecalculated;
use App\Listeners\Realtime\PublishVisitChanged;
use App\Services\Scheduling\ExpectedTimeResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Request-scoped, because it memoises each session's ordering to answer
        // a whole queue in one query rather than one per appointment. Scoped
        // rather than singleton so a long-lived worker cannot carry one
        // request's ordering into the next.
        $this->app->scoped(ExpectedTimeResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
        $this->configureRealtimeListeners();
    }

    /**
     * PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §2 — registered explicitly,
     * matching this file's existing style, rather than relying on listener
     * auto-discovery.
     */
    private function configureRealtimeListeners(): void
    {
        Event::listen(VisitChanged::class, PublishVisitChanged::class);
        Event::listen(SessionLifecycleChanged::class, PublishSessionLifecycleChanged::class);
        Event::listen(SessionQueueRecalculated::class, PublishSessionQueueRecalculated::class);
    }

    /**
     * Named limiters for the /api/v1 surface.
     *
     * The inline throttles on the legacy auth routes (throttle:10,1 on refresh,
     * throttle:5,1 on staff login) are intentionally left alone.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api-public', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('api-read', fn (Request $request) => Limit::perMinute(120)->by($this->actorKey($request)));

        RateLimiter::for('api-write', fn (Request $request) => Limit::perMinute(20)->by($this->actorKey($request)));
    }

    /**
     * Throttle key for an authenticated actor.
     *
     * The model class is part of the key so patient #5 and staff #5 can never
     * share a bucket — without it, one role's traffic would throttle the other's.
     */
    private function actorKey(Request $request): string
    {
        $user = $request->user();

        return $user
            ? $user::class.':'.$user->getAuthIdentifier()
            : 'ip:'.$request->ip();
    }
}
