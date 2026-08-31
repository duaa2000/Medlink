<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * NOTIFICATION_SYSTEM_PLAN.md §3.5 — where a Patient's or ClinicStaff
     * member's FCM registration tokens live. Nothing in the schema before this
     * could address a device.
     *
     * Polymorphic rather than two tables, so registration, pruning and the
     * `routeNotificationForFcm()` lookup are each written once for both actor
     * types. `owner_type` stores a short morph alias (`patient`,
     * `clinic_staff`) registered in AppServiceProvider, never a PHP class
     * name: a namespace change must not orphan a device.
     *
     * `token` is unique because it identifies a physical device installation,
     * not a person. Reinstalling the app, or handing the device to another
     * user, produces the same token bound to a different owner — so
     * registration reassigns the row rather than inserting a duplicate, and
     * the unique index is what makes that reassignment safe under concurrent
     * requests (DeviceTokenService::register()).
     *
     * `last_seen_at` drives the 60-day staleness prune in §3.7. It is set on
     * every registration, which is how a live installation announces itself.
     *
     * No `is_active` flag: an invalid token is deleted outright (§3.7), since
     * a dead device identifier carries no audit or medical value and keeping
     * it would only invite sending to it again.
     */
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type', 40);
            $table->unsignedBigInteger('owner_id');

            // 512 rather than 255: FCM registration tokens are typically ~163
            // characters but are not contractually bounded at 255, and a
            // truncated token fails silently at send time. 512 utf8mb4 bytes
            // still fits InnoDB's 3072-byte index limit.
            $table->string('token', 512);

            $table->enum('platform', ['android', 'ios', 'web']);
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique('token');
            $table->index(['owner_type', 'owner_id']);
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
