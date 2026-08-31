<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * NOTIFICATION_SYSTEM_PLAN.md §3.6 — turns the scaffolded `notifications`
     * table from a bare request log into a delivery record, additively. Every
     * pre-existing column keeps its name and meaning; nothing is dropped.
     *
     * Two changes go beyond the column list in §3.6, both forced by the
     * catalogue the plan itself defines, and both flagged for review:
     *
     * 1. `clinic_staff_id` + a nullable `patient_id`. S1–S4 (§2.2) are
     *    addressed to a ClinicStaff member, and the table could previously
     *    only address a Patient. Storing the visit's patient in `patient_id`
     *    for a staff-facing row would misstate the recipient and corrupt every
     *    "what was this person sent" query, so the recipient is modelled
     *    honestly instead: exactly one of the two is set. That invariant is
     *    enforced in App\Models\Notification, not by a CHECK constraint,
     *    because MySQL's is not portable to the SQLite used by some tooling.
     *
     * 2. Five new `purpose` values. §3.6 names three (`staff_consultation_open`,
     *    `staff_session_not_started`, `staff_capacity_reached`). The catalogue
     *    additionally needs a home for P2 booking confirmation — §2.1 cites
     *    `purpose='confirmation'`, which has never existed in this enum — and
     *    for S3, which must not share `cancellation` with P7/P8 or their
     *    documented dedupe keys would collide on the same visit. The remaining
     *    patient-facing types reuse existing values (see App\Enums\NotificationType).
     *
     * `channel` is NOT NULL with an `fcm` default rather than nullable: the
     * table has never had a writer — no dispatch mechanism existed before this
     * feature — so there are no legacy rows for which a default would invent a
     * delivery channel that never happened.
     *
     * `dedupe_key` is the single mechanism behind every deduplication rule in
     * §2 (the 30-, 15- and 7-minute buckets, and the actor/recipient variants).
     * It is uniquely indexed so the database rejects a double-send outright,
     * rather than trusting a check-then-insert that a concurrent worker or an
     * overlapping scheduler tick could interleave (CLAUDE.md §8).
     */
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->foreignId('clinic_staff_id')
                ->nullable()
                ->after('patient_id')
                ->constrained('clinic_staff')
                ->nullOnDelete()
                ->cascadeOnUpdate();

            $table->enum('channel', ['fcm', 'sms'])->default('fcm')->after('purpose');
            $table->enum('status', ['pending', 'sent', 'failed'])->default('pending')->after('channel');
            $table->dateTime('sent_at')->nullable()->after('status');
            $table->string('provider_message_id', 255)->nullable()->after('sent_at');

            // A short, non-PHI failure code such as `token_invalid` or
            // `no_token` — never a raw provider error body, which can echo
            // request content back into the database.
            $table->string('failure_reason', 100)->nullable()->after('provider_message_id');

            $table->string('dedupe_key', 191)->nullable()->after('failure_reason');

            $table->unique('dedupe_key');
            $table->index(['status', 'requested_at']);
        });

        // Separated from the Blueprint above: both are MODIFY statements on
        // existing columns, and keeping them apart makes the additive changes
        // above reviewable on their own.
        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('patient_id')->nullable()->change();

            $table->enum('purpose', [
                // Pre-existing, unchanged.
                'reminder',
                'confirmation_24h',
                'queue_update',
                'emergency_notice',
                'cancellation',
                // Added by this migration.
                'booking_confirmation',
                'staff_patient_cancelled',
                'staff_consultation_open',
                'staff_session_not_started',
                'staff_capacity_reached',
            ])->change();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique(['dedupe_key']);
            $table->dropIndex(['status', 'requested_at']);
            $table->dropConstrainedForeignId('clinic_staff_id');

            $table->dropColumn([
                'channel',
                'status',
                'sent_at',
                'provider_message_id',
                'failure_reason',
                'dedupe_key',
            ]);
        });

        // Reversing the two MODIFYs is only safe once the rows that depend on
        // the relaxed shape are gone, which dropping `clinic_staff_id` above
        // guarantees for the recipient column.
        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('patient_id')->nullable(false)->change();

            $table->enum('purpose', [
                'reminder',
                'confirmation_24h',
                'queue_update',
                'emergency_notice',
                'cancellation',
            ])->change();
        });
    }
};
