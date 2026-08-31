<?php

namespace Tests\Feature\Notifications;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPurpose;
use App\Enums\NotificationStatus;
use App\Models\Clinic;
use App\Models\DeviceToken;
use App\Models\Notification;
use App\Models\Patient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.7 — the retention policy: notifications are
 * archived after 90 days, stale device tokens are removed after 60.
 */
class PruneOldNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function notificationRequestedAt(CarbonImmutable $requestedAt): Notification
    {
        return Notification::query()->create([
            'clinic_id' => Clinic::factory()->create()->id,
            'patient_id' => Patient::factory()->create()->id,
            'purpose' => NotificationPurpose::BookingConfirmation,
            'channel' => NotificationChannel::Fcm,
            'status' => NotificationStatus::Sent,
            'dedupe_key' => 'prune-'.$requestedAt->getTimestamp().'-'.uniqid(),
            'requested_at' => $requestedAt,
        ]);
    }

    // ------------------------------------------------------- notifications

    public function test_a_notification_past_the_retention_window_is_archived(): void
    {
        $old = $this->notificationRequestedAt(CarbonImmutable::now()->subDays(91));

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertSoftDeleted('notifications', ['id' => $old->id]);
    }

    /**
     * Soft-deleted, never destroyed: the record of what somebody was told has to
     * survive so "why did I never hear about this" stays answerable.
     */
    public function test_an_archived_notification_is_still_in_the_table(): void
    {
        $old = $this->notificationRequestedAt(CarbonImmutable::now()->subDays(120));

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertSame(0, Notification::query()->count());
        $this->assertSame(1, Notification::withTrashed()->whereKey($old->id)->count());
    }

    public function test_a_recent_notification_is_left_alone(): void
    {
        $recent = $this->notificationRequestedAt(CarbonImmutable::now()->subDays(89));

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertNotSoftDeleted('notifications', ['id' => $recent->id]);
    }

    public function test_the_retention_window_comes_from_config(): void
    {
        config()->set('notifications.notification_retention_days', 7);

        $justOutside = $this->notificationRequestedAt(CarbonImmutable::now()->subDays(8));
        $justInside = $this->notificationRequestedAt(CarbonImmutable::now()->subDays(6));

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertSoftDeleted('notifications', ['id' => $justOutside->id]);
        $this->assertNotSoftDeleted('notifications', ['id' => $justInside->id]);
    }

    // ------------------------------------------------------- device tokens

    public function test_a_device_token_unseen_past_the_window_is_deleted(): void
    {
        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'stale',
            'last_seen_at' => CarbonImmutable::now()->subDays(61),
        ]);

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertDatabaseMissing('device_tokens', ['token' => 'stale']);
    }

    public function test_a_recently_seen_device_token_is_kept(): void
    {
        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'live',
            'last_seen_at' => CarbonImmutable::now()->subDays(59),
        ]);

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertDatabaseHas('device_tokens', ['token' => 'live']);
    }

    /**
     * A token that never announced itself falls back to when it was created,
     * so a null cannot keep a dead row in the table for ever.
     */
    public function test_a_never_seen_token_is_pruned_on_its_creation_date(): void
    {
        $patient = Patient::factory()->create();

        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'never-seen-old',
            'last_seen_at' => null,
            'created_at' => CarbonImmutable::now()->subDays(90),
        ]);

        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'never-seen-new',
            'last_seen_at' => null,
            'created_at' => CarbonImmutable::now()->subDay(),
        ]);

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertDatabaseMissing('device_tokens', ['token' => 'never-seen-old']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'never-seen-new']);
    }

    public function test_the_token_window_comes_from_config(): void
    {
        config()->set('notifications.stale_device_token_days', 5);

        $patient = Patient::factory()->create();
        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'six-days',
            'last_seen_at' => CarbonImmutable::now()->subDays(6),
        ]);

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertDatabaseMissing('device_tokens', ['token' => 'six-days']);
    }

    // ------------------------------------------------------------- general

    /**
     * The two windows are independent: pruning tokens must not archive a
     * notification that is still inside its own, longer window.
     */
    public function test_the_two_windows_are_applied_independently(): void
    {
        $patient = Patient::factory()->create();

        $notification = $this->notificationRequestedAt(CarbonImmutable::now()->subDays(70));
        DeviceToken::factory()->ownedBy($patient)->create([
            'token' => 'seventy-days',
            'last_seen_at' => CarbonImmutable::now()->subDays(70),
        ]);

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertNotSoftDeleted('notifications', ['id' => $notification->id]);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'seventy-days']);
    }

    public function test_the_command_touches_no_other_records(): void
    {
        $patient = Patient::factory()->create();
        $clinic = Clinic::factory()->create();

        $patientBefore = $patient->fresh()->toArray();
        $clinicBefore = $clinic->fresh()->toArray();

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertSame($patientBefore, $patient->fresh()->toArray());
        $this->assertSame($clinicBefore, $clinic->fresh()->toArray());
    }

    public function test_an_empty_table_is_a_clean_no_op(): void
    {
        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertSame(0, Notification::withTrashed()->count());
        $this->assertSame(0, DeviceToken::query()->count());
    }

    /**
     * Crosses the 1000-row batch boundary deliberately, so this exercises the
     * loop's second pass rather than just its exit. Batched deletion also has to
     * terminate — a loop that re-selected rows it had already soft-deleted would
     * never finish, which is why the count is asserted rather than a timeout
     * relied upon.
     */
    public function test_a_backlog_larger_than_one_batch_is_fully_pruned(): void
    {
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();
        $requestedAt = CarbonImmutable::now()->subDays(100);

        $rows = [];

        foreach (range(1, 1200) as $index) {
            $rows[] = [
                'clinic_id' => $clinic->id,
                'patient_id' => $patient->id,
                'purpose' => NotificationPurpose::BookingConfirmation->value,
                'channel' => NotificationChannel::Fcm->value,
                'status' => NotificationStatus::Sent->value,
                'dedupe_key' => 'bulk-'.$index,
                'requested_at' => $requestedAt,
                'created_at' => $requestedAt,
                'updated_at' => $requestedAt,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Notification::query()->insert($chunk);
        }

        $this->artisan('notifications:prune-old')->assertSuccessful();

        $this->assertSame(0, Notification::query()->count());
        $this->assertSame(1200, Notification::withTrashed()->count());
    }

    public function test_the_prune_command_is_scheduled_daily(): void
    {
        $scheduled = collect(app(Schedule::class)->events())
            ->map(fn ($event): string => $event->command.' @ '.$event->expression);

        $this->assertTrue($scheduled->contains(
            fn (string $entry): bool => str_contains($entry, 'notifications:prune-old')
                && str_contains($entry, '0 0 * * *')
        ));
    }
}
