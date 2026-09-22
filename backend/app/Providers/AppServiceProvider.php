<?php

namespace App\Providers;

use App\Events\CapacityThresholdReached;
use App\Events\SessionDelayTicked;
use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Events\VisitPostponed;
use App\Listeners\Notifications\SendBookingConfirmation;
use App\Listeners\Notifications\SendCancellationNotice;
use App\Listeners\Notifications\SendCapacityAlert;
use App\Listeners\Notifications\SendDelayNotice;
use App\Listeners\Notifications\SendEmergencyNotice;
use App\Listeners\Notifications\SendPostponementNotice;
use App\Listeners\Realtime\PublishSessionDelayTicked;
use App\Listeners\Realtime\PublishSessionLifecycleChanged;
use App\Listeners\Realtime\PublishSessionQueueRecalculated;
use App\Listeners\Realtime\PublishVisitChanged;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Services\Scheduling\ExpectedTimeResolver;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        $this->configureNotificationListeners();
        $this->configureMorphMap();
        $this->configureRememberMeDuration();
    }

    /**
     * `staff_web` is deliberately excluded — see config/auth.php's
     * `remember_ttl_days` doc block.
     */
    private function configureRememberMeDuration(): void
    {
        $days = (int) config('auth.remember_ttl_days', 20);

        foreach (['web', 'patient_web'] as $guardName) {
            $guard = Auth::guard($guardName);

            if ($guard instanceof SessionGuard) {
                $guard->setRememberDuration($days * 24 * 60);
            }
        }
    }

    /**
     * NOTIFICATION_SYSTEM_PLAN.md §3.3 — push notifications ride the same
     * domain events the SSE listeners already use, registered explicitly here
     * in the same style.
     *
     * Deliberately additional to configureRealtimeListeners() rather than folded
     * into it: the two subscribe to the same events for unrelated reasons, and
     * one failing must not be able to take the other's delivery with it.
     */
    private function configureNotificationListeners(): void
    {
        Event::listen(VisitChanged::class, SendBookingConfirmation::class);
        Event::listen(VisitChanged::class, SendCancellationNotice::class);

        // P5 watches both events that can move a session's delay accumulator.
        Event::listen(SessionLifecycleChanged::class, SendDelayNotice::class);
        Event::listen(SessionQueueRecalculated::class, SendDelayNotice::class);

        Event::listen(SessionLifecycleChanged::class, SendEmergencyNotice::class);
        Event::listen(CapacityThresholdReached::class, SendCapacityAlert::class);

        // P9 / S5 — one dedicated event per moved appointment; see
        // PostponementService::publish() and VisitPostponed's own docblock for
        // why VisitChanged('postponed', ...) isn't enough on its own.
        Event::listen(VisitPostponed::class, SendPostponementNotice::class);
    }

    /**
     * Stable aliases for the polymorphic `device_tokens.owner_type`
     * (NOTIFICATION_SYSTEM_PLAN.md §3.5).
     *
     * morphMap rather than enforceMorphMap: it fixes the two types this feature
     * stores without forbidding an unmapped polymorphic relation elsewhere in
     * the app, which enforcing would turn into a runtime error far from here.
     */
    private function configureMorphMap(): void
    {
        Relation::morphMap([
            'patient' => Patient::class,
            'clinic_staff' => ClinicStaff::class,
        ]);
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

        // Live-delay ticks (BroadcastLiveDelayTicks) dispatch SessionQueueRecalculated
        // itself for the in-progress-overrun case, so it needs no extra
        // registration here — only the new event this task adds.
        Event::listen(SessionDelayTicked::class, PublishSessionDelayTicked::class);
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
