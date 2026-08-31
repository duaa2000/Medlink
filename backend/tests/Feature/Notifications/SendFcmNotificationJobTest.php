<?php

namespace Tests\Feature\Notifications;

use App\Enums\DevicePlatform;
use App\Enums\NotificationChannel;
use App\Enums\NotificationStatus;
use App\Enums\NotificationType;
use App\Jobs\SendFcmNotification;
use App\Models\Clinic;
use App\Models\DeviceToken;
use App\Models\Notification;
use App\Models\Patient;
use App\Notifications\Channels\FcmAccessToken;
use App\Notifications\Channels\FcmChannel;
use App\Services\Notifications\DeviceTokenService;
use App\Services\Notifications\NotificationLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §5.3 — how delivery ends, for each of the
 * outcomes the plan names.
 */
class SendFcmNotificationJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A configured-looking environment, so these tests exercise the send
        // path rather than the "not configured" short circuit.
        config()->set('notifications.fcm.project_id', 'medlink-test');
        config()->set('notifications.fcm.credentials', __FILE__);

        // Seeding the cached bearer token stands in for the service-account
        // exchange, which needs a real RSA key. What is under test here is the
        // send and its outcomes, not Google's OAuth handshake.
        Cache::put(FcmAccessToken::CACHE_KEY, 'test-bearer-token', 3600);
    }

    /**
     * @param  array<string, mixed>  $sendResponse
     */
    private function fakeFcm(array $sendResponse, int $status = 200): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response($sendResponse, $status)]);
    }

    private function claimFor(Patient $patient): Notification
    {
        return app(NotificationLedger::class)->claim(
            NotificationType::BookingConfirmation,
            $patient,
            NotificationChannel::Fcm,
            'job-test-'.$patient->id,
            ['clinic_id' => (int) Clinic::factory()->create()->id],
        );
    }

    /**
     * @param  array<string, string>  $data
     */
    private function runJob(Notification|int $notification, array $data = []): void
    {
        $id = $notification instanceof Notification ? (int) $notification->id : $notification;

        (new SendFcmNotification($id, $data))->handle(
            app(FcmChannel::class),
            app(DeviceTokenService::class),
            app(NotificationLedger::class),
        );
    }

    public function test_a_successful_send_marks_the_notification_sent(): void
    {
        $this->fakeFcm(['name' => 'projects/medlink-test/messages/abc123']);

        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'good-token']);
        $notification = $this->claimFor($patient);

        $this->runJob($notification, ['type' => 'booking_confirmation']);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Sent, $notification->status);
        $this->assertSame('projects/medlink-test/messages/abc123', $notification->provider_message_id);
        $this->assertNotNull($notification->sent_at);
        $this->assertNull($notification->failure_reason);
    }

    /**
     * A recipient with no registered device is an expected state, recorded
     * rather than treated as a fault (§5.3).
     */
    public function test_a_recipient_with_no_device_is_recorded_as_no_token(): void
    {
        $this->fakeFcm(['name' => 'ignored']);

        $patient = Patient::factory()->create();
        $notification = $this->claimFor($patient);

        $this->runJob($notification);

        $notification->refresh();

        $this->assertSame(NotificationStatus::Failed, $notification->status);
        $this->assertSame('no_token', $notification->failure_reason);
        Http::assertNothingSent();
    }

    /**
     * §3.7 — a token FCM has permanently rejected is deleted, so it is never
     * attempted again.
     */
    public function test_an_unregistered_token_is_deleted(): void
    {
        $this->fakeFcm(['error' => ['status' => 'UNREGISTERED']], 404);

        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'dead-token']);
        $notification = $this->claimFor($patient);

        $this->runJob($notification);

        $this->assertDatabaseMissing('device_tokens', ['token' => 'dead-token']);
        $this->assertSame(NotificationStatus::Failed, $notification->refresh()->status);
        $this->assertSame('token_invalid', $notification->failure_reason);
    }

    /**
     * A transient failure must not cost the user their registration.
     */
    public function test_a_server_error_does_not_delete_the_token(): void
    {
        $this->fakeFcm(['error' => ['status' => 'INTERNAL']], 503);

        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'live-token']);
        $notification = $this->claimFor($patient);

        $this->runJob($notification);

        $this->assertDatabaseHas('device_tokens', ['token' => 'live-token']);
        $this->assertSame('http_503', $notification->refresh()->failure_reason);
    }

    /**
     * Reaching one device is delivery: a stale token on an old handset must not
     * mark a notification the patient actually received as failed.
     */
    public function test_delivery_to_one_of_several_devices_counts_as_sent(): void
    {
        Http::fake([
            'fcm.googleapis.com/*' => Http::sequence()
                ->push(['error' => ['status' => 'UNREGISTERED']], 404)
                ->push(['name' => 'projects/medlink-test/messages/ok'], 200),
        ]);

        $patient = Patient::factory()->create();
        // Ordered by last_seen_at descending, so the current phone is attempted
        // second and the dead one first — which is the case worth proving.
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'current-phone', 'last_seen_at' => now()]);
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'old-handset', 'last_seen_at' => now()->subDay()]);
        $notification = $this->claimFor($patient);

        $this->runJob($notification);

        $this->assertSame(NotificationStatus::Sent, $notification->refresh()->status);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'current-phone']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'old-handset']);
    }

    /**
     * An environment with no Firebase credentials must still function: the
     * notification is recorded as undeliverable, and nothing throws.
     */
    public function test_an_unconfigured_environment_records_the_failure_without_throwing(): void
    {
        config()->set('notifications.fcm.project_id', null);
        config()->set('notifications.fcm.credentials', null);
        Http::fake();

        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'any-token']);
        $notification = $this->claimFor($patient);

        $this->runJob($notification);

        $this->assertSame('fcm_not_configured', $notification->refresh()->failure_reason);
        Http::assertNothingSent();
    }

    /**
     * The payload is data-only and identifier-shaped (§5.1) — no patient name
     * or phone number reaches Google.
     */
    public function test_the_outgoing_payload_carries_no_patient_identifying_text(): void
    {
        $this->fakeFcm(['name' => 'projects/medlink-test/messages/x']);

        $patient = Patient::factory()->create(['full_name' => 'Zainab AlSayed', 'phone' => '0999123456']);
        DeviceToken::factory()->ownedBy($patient)->create(['token' => 'tok']);
        $notification = $this->claimFor($patient);

        $this->runJob($notification, ['type' => 'booking_confirmation', 'visit_id' => '5']);

        Http::assertSent(function ($request): bool {
            $body = $request->body();

            return str_contains($request->url(), 'fcm.googleapis.com')
                && str_contains($body, 'booking_confirmation')
                && ! str_contains($body, 'Zainab')
                && ! str_contains($body, '0999123456');
        });
    }

    public function test_a_missing_notification_row_is_a_no_op(): void
    {
        Http::fake();

        $this->runJob(999999);

        Http::assertNothingSent();
    }

    public function test_the_job_retries_a_bounded_number_of_times(): void
    {
        $job = new SendFcmNotification(1, []);

        $this->assertSame(3, $job->tries);
        $this->assertSame([10, 60], $job->backoff);
    }

    public function test_device_platform_enum_round_trips(): void
    {
        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'p',
            'platform' => DevicePlatform::Ios,
        ]);

        $this->assertSame(DevicePlatform::Ios, $patient->deviceTokens()->sole()->platform);
    }
}
