<?php

namespace Tests\Feature;

use App\Events\CapacityThresholdReached;
use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Listeners\Notifications\SendBookingConfirmation;
use App\Listeners\Notifications\SendCancellationNotice;
use App\Listeners\Notifications\SendCapacityAlert;
use App\Listeners\Notifications\SendDelayNotice;
use App\Listeners\Notifications\SendEmergencyNotice;
use App\Listeners\Realtime\PublishSessionLifecycleChanged;
use App\Listeners\Realtime\PublishSessionQueueRecalculated;
use App\Listeners\Realtime\PublishVisitChanged;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Guards against every listener in app/Listeners firing twice per event.
 *
 * AppServiceProvider registers every listener explicitly and says so in its
 * own doc comments ("registered explicitly ... rather than relying on
 * listener auto-discovery"). That intent went unenforced: Illuminate\
 * Foundation\Application::configure() calls withEvents() (discovery ON by
 * default) before bootstrap/app.php runs, so without an explicit
 * ->withEvents(discover: false) override, Laravel's auto-discovery scanned
 * app/Listeners and registered every class there a second time. Each of the
 * events below fired every listener twice — two SSE publishes per state
 * change, and two notification-dispatch attempts per booking (silently
 * absorbed only because NotificationDispatcher dedupes on write).
 *
 * This test asserts the listener *count* per event, so a regression here
 * fails immediately and specifically, rather than surfacing indirectly as
 * doubled counts in PublishListenerPayloadTest or NotificationTriggerTest.
 */
class EventListenerRegistrationTest extends TestCase
{
    public function test_visit_changed_has_no_duplicate_listeners(): void
    {
        $this->assertListenersOnce(VisitChanged::class, [
            PublishVisitChanged::class,
            SendBookingConfirmation::class,
            SendCancellationNotice::class,
        ]);
    }

    public function test_session_lifecycle_changed_has_no_duplicate_listeners(): void
    {
        $this->assertListenersOnce(SessionLifecycleChanged::class, [
            PublishSessionLifecycleChanged::class,
            SendDelayNotice::class,
            SendEmergencyNotice::class,
        ]);
    }

    public function test_session_queue_recalculated_has_no_duplicate_listeners(): void
    {
        $this->assertListenersOnce(SessionQueueRecalculated::class, [
            PublishSessionQueueRecalculated::class,
            SendDelayNotice::class,
        ]);
    }

    public function test_capacity_threshold_reached_has_no_duplicate_listeners(): void
    {
        $this->assertListenersOnce(CapacityThresholdReached::class, [
            SendCapacityAlert::class,
        ]);
    }

    /**
     * @param  class-string  $event
     * @param  list<class-string>  $expectedListeners
     */
    private function assertListenersOnce(string $event, array $expectedListeners): void
    {
        $registered = Event::getRawListeners()[$event] ?? [];

        $this->assertCount(
            count($expectedListeners),
            $registered,
            "{$event} has ".count($registered).' registered listener(s), expected exactly '
            .count($expectedListeners).'. If this grew, a listener is firing more than once '
            .'per event — check that event discovery stays disabled in bootstrap/app.php.',
        );

        foreach ($expectedListeners as $listener) {
            $this->assertContains($listener, $registered, "{$listener} is not registered for {$event}.");
        }
    }
}
