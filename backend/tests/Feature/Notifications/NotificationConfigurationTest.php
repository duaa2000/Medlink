<?php

namespace Tests\Feature\Notifications;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.1 / §7.2 — the channel map is the only place
 * that decides delivery, every type is Firebase-only today, and no SMS
 * implementation has crept in.
 */
class NotificationConfigurationTest extends TestCase
{
    public function test_every_notification_type_has_a_configured_channel(): void
    {
        foreach (NotificationType::cases() as $type) {
            $this->assertNotSame(
                [],
                $type->channels(),
                "{$type->value} has no configured channel and would never be delivered.",
            );
        }
    }

    /**
     * The current product direction (§1): Firebase only, everywhere.
     */
    public function test_every_notification_type_resolves_to_firebase_only_today(): void
    {
        foreach (NotificationType::cases() as $type) {
            $this->assertSame(
                [NotificationChannel::Fcm],
                $type->channels(),
                "{$type->value} is not Firebase-only.",
            );
        }
    }

    /**
     * SMS stays designed-in but unbuilt (§7.2). The enum value exists so a
     * later switch is a config edit; nothing may ship that resolves it.
     */
    public function test_sms_is_a_valid_channel_value_but_is_not_configured_anywhere(): void
    {
        $this->assertNotNull(NotificationChannel::tryFrom('sms'));

        foreach (config('notifications.channels') as $type => $channels) {
            $this->assertNotContains('sms', $channels, "{$type} is configured for SMS, which is deferred.");
        }
    }

    public function test_no_sms_channel_implementation_exists(): void
    {
        // Named as a string rather than imported: the assertion is precisely
        // that this class does not exist, and an import would read as though it
        // were expected to.
        $this->assertFalse(
            class_exists('App\Notifications\Channels\SmsChannel'),
            'An SMS channel shipped while §7.2 defers it.',
        );
    }

    /**
     * P9's deferral (§7.1) was lifted by product decision: `postponement` and
     * `staff_postponement` are real types now, each mapped to `fcm` like
     * everything else.
     */
    public function test_postponement_notification_types_exist_and_are_firebase_only(): void
    {
        $this->assertNotNull(NotificationType::tryFrom('postponement'));
        $this->assertNotNull(NotificationType::tryFrom('staff_postponement'));

        $this->assertSame(['fcm'], config('notifications.channels.postponement'));
        $this->assertSame(['fcm'], config('notifications.channels.staff_postponement'));
    }

    /**
     * The config key set and the enum must not drift apart: a key with no case
     * is dead config, and a case with no key is an undeliverable notification.
     */
    public function test_the_config_map_and_the_enum_agree(): void
    {
        $this->assertEqualsCanonicalizing(
            array_column(NotificationType::cases(), 'value'),
            array_keys(config('notifications.channels')),
        );
    }

    public function test_each_type_maps_to_exactly_one_purpose(): void
    {
        $purposes = array_map(
            fn (NotificationType $type): string => $type->purpose()->value,
            NotificationType::cases(),
        );

        $this->assertSame(
            count($purposes),
            count(array_unique($purposes)),
            'Two notification types share a purpose, so their dedupe keys could collide.',
        );
    }

    public function test_staff_facing_types_are_exactly_the_five_in_the_catalogue(): void
    {
        $staffFacing = array_values(array_map(
            fn (NotificationType $type): string => $type->value,
            array_filter(NotificationType::cases(), fn (NotificationType $type): bool => $type->isStaffFacing()),
        ));

        $this->assertEqualsCanonicalizing([
            'staff_consultation_open',
            'staff_session_not_started',
            'staff_patient_cancelled',
            'staff_capacity_reached',
            'staff_postponement',
        ], $staffFacing);
    }
}
