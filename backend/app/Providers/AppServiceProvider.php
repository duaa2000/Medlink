<?php

namespace App\Providers;

use App\Services\Scheduling\ExpectedTimeResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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
