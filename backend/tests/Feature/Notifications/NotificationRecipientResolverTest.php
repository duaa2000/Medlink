<?php

namespace Tests\Feature\Notifications;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Services\Notifications\NotificationRecipientResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §2.2 — the secretary-then-doctor rule that every
 * staff-facing notification (S1–S4) resolves its recipients through.
 */
class NotificationRecipientResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): NotificationRecipientResolver
    {
        return app(NotificationRecipientResolver::class);
    }

    private function staffFor(Clinic $clinic, string $role, string $status = 'active'): ClinicStaff
    {
        return ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'doctor_id' => $clinic->doctor_id,
            'role' => $role,
            'status' => $status,
        ]);
    }

    public function test_secretaries_are_the_recipients_when_the_clinic_has_them(): void
    {
        $clinic = Clinic::factory()->create();
        $secretary = $this->staffFor($clinic, 'secretary');
        $this->staffFor($clinic, 'doctor');

        $recipients = $this->resolver()->staffForClinic((int) $clinic->id);

        $this->assertSame([$secretary->id], $recipients->pluck('id')->all());
    }

    public function test_every_active_secretary_is_included(): void
    {
        $clinic = Clinic::factory()->create();
        $first = $this->staffFor($clinic, 'secretary');
        $second = $this->staffFor($clinic, 'secretary');

        $recipients = $this->resolver()->staffForClinic((int) $clinic->id);

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            $recipients->pluck('id')->all(),
        );
    }

    public function test_falls_back_to_the_doctor_when_no_secretary_exists(): void
    {
        $clinic = Clinic::factory()->create();
        $doctor = $this->staffFor($clinic, 'doctor');

        $recipients = $this->resolver()->staffForClinic((int) $clinic->id);

        $this->assertSame([$doctor->id], $recipients->pluck('id')->all());
    }

    /**
     * A suspended employee is not a recipient, and their presence must not
     * suppress the doctor fallback — otherwise a clinic whose only secretary is
     * inactive would silently receive nothing.
     */
    public function test_an_inactive_secretary_neither_receives_nor_blocks_the_fallback(): void
    {
        $clinic = Clinic::factory()->create();
        $this->staffFor($clinic, 'secretary', status: 'inactive');
        $doctor = $this->staffFor($clinic, 'doctor');

        $recipients = $this->resolver()->staffForClinic((int) $clinic->id);

        $this->assertSame([$doctor->id], $recipients->pluck('id')->all());
    }

    public function test_a_soft_deleted_secretary_neither_receives_nor_blocks_the_fallback(): void
    {
        $clinic = Clinic::factory()->create();
        $this->staffFor($clinic, 'secretary')->delete();
        $doctor = $this->staffFor($clinic, 'doctor');

        $recipients = $this->resolver()->staffForClinic((int) $clinic->id);

        $this->assertSame([$doctor->id], $recipients->pluck('id')->all());
    }

    /**
     * Cross-clinic isolation: another clinic's secretary is never a recipient,
     * however few staff this clinic has.
     */
    public function test_staff_from_another_clinic_are_never_recipients(): void
    {
        $clinic = Clinic::factory()->create();
        $other = Clinic::factory()->create();

        $this->staffFor($other, 'secretary');
        $this->staffFor($other, 'doctor');

        $this->assertTrue($this->resolver()->staffForClinic((int) $clinic->id)->isEmpty());
    }

    /**
     * An empty result is a legitimate answer, not an error — callers treat it
     * as "nobody to tell".
     */
    public function test_a_clinic_with_no_active_staff_resolves_to_nobody(): void
    {
        $clinic = Clinic::factory()->create();
        $this->staffFor($clinic, 'doctor', status: 'inactive');

        $this->assertTrue($this->resolver()->staffForClinic((int) $clinic->id)->isEmpty());
    }
}
