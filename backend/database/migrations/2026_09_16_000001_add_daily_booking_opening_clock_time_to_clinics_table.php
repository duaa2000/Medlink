<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A fixed wall-clock opening time for the Daily booking window.
     *
     * Scheduling Spec §7.1 lets the clinic employee choose when the window
     * opens and, until now, expressed that choice only as
     * `daily_booking_opens_minutes_before` — minutes counted back from *that
     * session's* planned start. That cannot express "the window opens at 08:00,
     * every working day": a clinic whose Sunday starts at 09:00 and whose
     * Monday starts at 10:00 would need 60 minutes on one day and 120 on the
     * other, and only one value can be stored.
     *
     * So the choice gains a second, equivalent shape:
     *
     *   daily_booking_opens_at         the clock time the window opens
     *   daily_booking_opens_days_before  0 = that morning, 1 = the evening before
     *
     * Both are additive and nullable-by-default. `opens_at` is NULL on every
     * existing row, and DailyBookingWindow::opensAt() falls back to the
     * minutes-before path whenever it is NULL — so **no existing clinic's
     * window moves by one second**, and nothing needs backfilling. A clinic
     * adopts the new shape by setting a time; clearing it returns to the old
     * one. Exactly one of the two governs any given clinic at any time, so
     * there is no second source of truth for a window that is open.
     *
     * `days_before` is a whole-day offset rather than a free integer because
     * §7.1 describes exactly two cases — same day or the day before — and a
     * wider range would invent configuration nobody specified. The bound is
     * enforced in the Form Request; the column is kept a plain tinyint since
     * MySQL CHECK constraints are not portable to the tooling some tasks use
     * (the same reasoning the notifications recipient invariant records).
     *
     * `daily_booking_closes_minutes_before` is deliberately untouched. It no
     * longer governs closure (§7.2 closes at the earliest of the session
     * midpoint, Daily Capacity, or staff stopping intake) and whether it is
     * repurposed or retired is still open — this migration does not decide it.
     */
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table) {
            $table->time('daily_booking_opens_at')
                ->nullable()
                ->after('daily_booking_opens_minutes_before');

            $table->unsignedTinyInteger('daily_booking_opens_days_before')
                ->default(0)
                ->after('daily_booking_opens_at');
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table) {
            $table->dropColumn(['daily_booking_opens_at', 'daily_booking_opens_days_before']);
        });
    }
};
