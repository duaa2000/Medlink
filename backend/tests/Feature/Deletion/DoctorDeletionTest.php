<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialization;
use App\Models\User;
use App\Services\Deletion\DoctorDeletionService;
use App\Services\Deletion\StaffAccessRevoker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Tests\TestCase;

class DoctorDeletionTest extends TestCase
{
    use BuildsClinicWorld;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
    }

    private function service(): DoctorDeletionService
    {
        return app(DoctorDeletionService::class);
    }

    /**
     * A doctor with two clinics, each with a full world of its own.
     *
     * @return array{doctor: Doctor, first: array<string, mixed>, second: array<string, mixed>}
     */
    private function doctorWithTwoClinics(?Patient $shared = null): array
    {
        $doctor = Doctor::factory()->create(['specialization_id' => Specialization::factory()->create()->id]);

        return [
            'doctor' => $doctor,
            'first' => $this->clinicWorld($doctor, $shared),
            'second' => $this->clinicWorld($doctor, $shared),
        ];
    }

    public function test_a_recoverable_deletion_removes_the_doctor_and_every_clinic_with_everything_in_it(): void
    {
        $shared = Patient::factory()->create();
        $set = $this->doctorWithTwoClinics($shared);
        $bystander = $this->clinicWorld(sharedPatient: $shared);
        $bystanderPrint = $this->fingerprintOf($bystander['clinic']);
        $specialization = $set['doctor']->specialization;

        $this->service()->delete($set['doctor'], DeletionMode::Soft, $this->admin);

        $this->assertSoftDeleted($set['doctor']);
        foreach (['first', 'second'] as $key) {
            foreach ($this->censusOf($set[$key]['clinic'], includingTrashed: false) as $table => $live) {
                $this->assertSame(0, $live, "{$key}: {$table} still has live rows");
            }
        }

        $this->assertSame($bystanderPrint, $this->fingerprintOf($bystander['clinic']));
        $this->assertNotNull($bystander['doctor']->fresh());
        $this->assertNotNull($shared->fresh());
        $this->assertNotNull($specialization->fresh());
    }

    public function test_a_permanent_deletion_leaves_no_trace_of_the_doctor_or_the_clinics(): void
    {
        $set = $this->doctorWithTwoClinics();
        $set['first']['clinic']->delete(); // trashed earlier: goes too
        $bystander = $this->clinicWorld();
        $bystanderPrint = $this->fingerprintOf($bystander['clinic']);

        $this->service()->delete($set['doctor'], DeletionMode::Permanent, $this->admin);

        $this->assertDatabaseMissing('doctors', ['id' => $set['doctor']->id]);
        $this->assertSame(0, Clinic::withTrashed()->where('doctor_id', $set['doctor']->id)->count());
        foreach (['first', 'second'] as $key) {
            foreach ($this->censusOf($set[$key]['clinic'], includingTrashed: true) as $table => $total) {
                $this->assertSame(0, $total, "{$key}: {$table} still has rows");
            }
        }
        $this->assertSame(0, ClinicStaff::withTrashed()->where('doctor_id', $set['doctor']->id)->count());
        $this->assertSame($bystanderPrint, $this->fingerprintOf($bystander['clinic']));
    }

    public function test_the_doctors_staff_lose_every_way_in(): void
    {
        $set = $this->doctorWithTwoClinics();
        $staffIds = collect([...$set['first']['staff'], ...$set['second']['staff']])->pluck('id');
        $this->assertGreaterThan(0, PersonalAccessToken::query()->whereIn('tokenable_id', $staffIds)->count());

        $this->service()->delete($set['doctor'], DeletionMode::Soft, $this->admin);

        $this->assertSame(0, PersonalAccessToken::query()->whereIn('tokenable_id', $staffIds)->count());
        $this->withToken($set['first']['bearers'][0])->getJson('/api/v1/staff/me')->assertUnauthorized();
    }

    public function test_the_phone_can_be_used_by_a_new_doctor_afterwards(): void
    {
        $doctor = Doctor::factory()->create(['phone' => '0933333333']);

        $this->service()->delete($doctor, DeletionMode::Soft, $this->admin);

        $this->assertNotNull(Doctor::factory()->create(['phone' => '0933333333']));
    }

    public function test_a_failure_leaves_the_doctor_and_every_clinic_untouched(): void
    {
        $set = $this->doctorWithTwoClinics();
        $before = [$this->fingerprintOf($set['first']['clinic']), $this->fingerprintOf($set['second']['clinic'])];

        // Fails while removing the second clinic's staff: the first clinic was
        // already emptied by then, and must come back.
        $this->app->instance(StaffAccessRevoker::class, new class extends StaffAccessRevoker
        {
            private int $calls = 0;

            public function revokeAllFor(array $staffIds, DeletionMode $mode): void
            {
                if (++$this->calls === 2) {
                    throw new RuntimeException('simulated failure');
                }
            }
        });

        try {
            app(DoctorDeletionService::class)->delete($set['doctor'], DeletionMode::Permanent, $this->admin);
            $this->fail('The simulated failure should have propagated.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertNotNull(Doctor::query()->find($set['doctor']->id));
        $this->assertSame($before, [$this->fingerprintOf($set['first']['clinic']), $this->fingerprintOf($set['second']['clinic'])]);
    }

    public function test_the_impact_adds_up_the_clinics(): void
    {
        $set = $this->doctorWithTwoClinics();

        $impact = $this->service()->impactOf($set['doctor']);

        $this->assertSame(2, $impact->counts['Clinics']);
        $this->assertSame(4, $impact->counts['Sessions']);
        $this->assertSame(16, $impact->counts['Appointments']);
        $this->assertSame(4, $impact->counts['Staff accounts']);
        $this->assertContains('1 session is running right now.', $impact->warnings);
    }
}
