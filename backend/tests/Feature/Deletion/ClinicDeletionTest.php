<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\DeviceToken;
use App\Models\Patient;
use App\Models\RefreshToken;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Auth\ClinicStaffAuthService;
use App\Services\Deletion\ClinicDeletionService;
use App\Services\Deletion\StaffAccessRevoker;
use App\Services\Sessions\SessionProvisioner;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Tests\TestCase;

class ClinicDeletionTest extends TestCase
{
    use BuildsClinicWorld;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
    }

    private function service(): ClinicDeletionService
    {
        return app(ClinicDeletionService::class);
    }

    // ------------------------------------------------------------ recoverable

    public function test_a_recoverable_deletion_trashes_every_row_of_the_clinic_with_one_timestamp(): void
    {
        $world = $this->clinicWorld();
        $other = $this->clinicWorld();
        $otherPrint = $this->fingerprintOf($other['clinic']);
        $liveBefore = $this->censusOf($world['clinic'], includingTrashed: false);

        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);

        foreach ($this->censusOf($world['clinic'], includingTrashed: false) as $table => $live) {
            $this->assertSame(0, $live, "{$table} still has live rows");
        }

        // Nothing was erased, only hidden: the totals are what they were.
        foreach ($this->censusOf($world['clinic'], includingTrashed: true) as $table => $total) {
            if ($table !== 'idempotency_keys') {
                $this->assertSame($liveBefore[$table], $total, "{$table} lost rows");
            }
        }

        $stamps = collect([
            Clinic::withTrashed()->find($world['clinic']->id)->deleted_at,
            ScheduleTemplate::withTrashed()->where('clinic_id', $world['clinic']->id)->first()->deleted_at,
            SessionVisit::withTrashed()->where('clinic_id', $world['clinic']->id)->first()->deleted_at,
            Visit::withTrashed()->where('clinic_id', $world['clinic']->id)->first()->deleted_at,
            ClinicStaff::withTrashed()->where('clinic_id', $world['clinic']->id)->first()->deleted_at,
        ])->map(fn ($at) => $at->toDateTimeString())->unique();
        $this->assertCount(1, $stamps, 'one deletion, one timestamp');

        $this->assertSame($otherPrint, $this->fingerprintOf($other['clinic']), 'another clinic was touched');
        $this->assertSame(0, $this->censusOf($world['clinic'], false)['idempotency_keys']);
    }

    public function test_the_doctor_the_patients_and_the_other_clinic_survive(): void
    {
        $shared = Patient::factory()->create();
        $world = $this->clinicWorld(sharedPatient: $shared);
        $other = $this->clinicWorld(sharedPatient: $shared);
        $patientsBefore = Patient::withTrashed()->count();

        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);

        $this->assertNotNull($world['doctor']->fresh());
        $this->assertNotNull($shared->fresh());
        $this->assertSame($patientsBefore, Patient::query()->count(), 'a patient was deleted');
        $this->assertNotNull($other['clinic']->fresh());
        $this->assertSame(1, $other['visits']['shared']->clinicPatient()->where('patient_id', $shared->id)->count());
    }

    public function test_every_way_in_for_the_clinics_staff_is_closed(): void
    {
        $world = $this->clinicWorld();
        $this->withToken($world['bearers'][0])->getJson('/api/v1/staff/me')->assertOk();

        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);

        $staffIds = ClinicStaff::withTrashed()->where('clinic_id', $world['clinic']->id)->pluck('id');
        $this->assertSame(0, PersonalAccessToken::query()->whereIn('tokenable_id', $staffIds)->count());
        $this->assertSame(0, DeviceToken::query()->whereIn('owner_id', $staffIds)->where('owner_type', 'clinic_staff')->count());
        $this->assertSame(0, RefreshToken::query()->whereIn('tokenable_id', $staffIds)->whereNull('revoked_at')->count());

        Auth::forgetGuards();
        $this->withToken($world['bearers'][0])->getJson('/api/v1/staff/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($world['bearers'][1])->getJson('/api/v1/staff/me')->assertUnauthorized();

        $this->expectException(ValidationException::class);
        app(ClinicStaffAuthService::class)->attemptLogin($world['staff'][0]->phone, 'password');
    }

    public function test_the_patients_no_longer_see_the_clinics_appointments_or_the_clinic(): void
    {
        $world = $this->clinicWorld();
        $patient = $world['visits']['waiting']->clinicPatient->patient;
        $bearer = app(ApiTokenService::class)->issueFor($patient, 'p', '127.0.0.1', ['*'])->accessToken;

        $this->withToken($bearer)->getJson('/api/v1/patient/visits')->assertOk()->assertJsonCount(1, 'data.items');

        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);

        Auth::forgetGuards();
        $this->withToken($bearer)->getJson('/api/v1/patient/visits')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/doctors/'.$world['doctor']->id)->assertStatus(404);
    }

    public function test_a_second_call_is_a_no_op_and_an_earlier_deletion_keeps_its_own_timestamp(): void
    {
        $world = $this->clinicWorld();
        $earlier = $world['templates'][0];
        $earlier->delete();
        $earlierStamp = ScheduleTemplate::withTrashed()->find($earlier->id)->deleted_at;

        $this->travel(1)->hour();
        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);
        $firstStamp = Clinic::withTrashed()->find($world['clinic']->id)->deleted_at;

        $this->travel(1)->hour();
        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);

        $this->assertTrue($firstStamp->equalTo(Clinic::withTrashed()->find($world['clinic']->id)->deleted_at));
        $this->assertTrue($earlierStamp->equalTo(ScheduleTemplate::withTrashed()->find($earlier->id)->deleted_at));
        $this->assertFalse($firstStamp->equalTo($earlierStamp));
    }

    // ------------------------------------------------------------ permanent

    public function test_a_permanent_deletion_leaves_nothing_of_the_clinic_behind_and_keeps_everything_else(): void
    {
        $shared = Patient::factory()->create();
        $world = $this->clinicWorld(sharedPatient: $shared);
        $world['templates'][0]->delete(); // a row trashed earlier goes too
        $other = $this->clinicWorld(sharedPatient: $shared);
        $otherPrint = $this->fingerprintOf($other['clinic']);

        $this->service()->delete($world['clinic'], DeletionMode::Permanent, $this->admin);

        foreach ($this->censusOf($world['clinic'], includingTrashed: true) as $table => $total) {
            $this->assertSame(0, $total, "{$table} still has rows");
        }

        $this->assertNotNull($world['doctor']->fresh());
        $this->assertNotNull($shared->fresh());
        $this->assertSame($otherPrint, $this->fingerprintOf($other['clinic']));
        $this->assertSame(0, PersonalAccessToken::query()->whereIn('tokenable_id', collect($world['staff'])->pluck('id'))->count());
        $this->assertSame(0, RefreshToken::query()->whereIn('tokenable_id', collect($world['staff'])->pluck('id'))->count());
    }

    // ------------------------------------------------------------ safety

    public function test_a_failure_in_the_middle_of_the_cascade_leaves_everything_untouched(): void
    {
        $world = $this->clinicWorld();
        $print = $this->fingerprintOf($world['clinic']);
        $census = $this->censusOf($world['clinic'], includingTrashed: false);

        // The revoker runs after the appointments, sessions and links are gone.
        $this->app->instance(StaffAccessRevoker::class, new class extends StaffAccessRevoker
        {
            public function revokeAllFor(array $staffIds, DeletionMode $mode): void
            {
                throw new RuntimeException('simulated failure');
            }
        });

        try {
            app(ClinicDeletionService::class)->delete($world['clinic'], DeletionMode::Permanent, $this->admin);
            $this->fail('The simulated failure should have propagated.');
        } catch (RuntimeException $failure) {
            $this->assertSame('simulated failure', $failure->getMessage());
        }

        $this->assertSame($census, $this->censusOf($world['clinic'], includingTrashed: false));
        $this->assertSame($print, $this->fingerprintOf($world['clinic']));
    }

    public function test_the_number_of_statements_does_not_grow_with_the_amount_of_data(): void
    {
        $small = $this->clinicWorld();
        $large = $this->clinicWorld();
        foreach (range(1, 40) as $i) {
            Visit::factory()->forSession($large['completed'])->completed()->create();
        }

        $statements = function (Clinic $clinic): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->service()->delete($clinic, DeletionMode::Soft, $this->admin);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($statements($small['clinic']), $statements($large['clinic']));
    }

    public function test_a_session_of_the_deleted_clinic_can_no_longer_be_locked_for_booking(): void
    {
        $world = $this->clinicWorld();

        $this->service()->delete($world['clinic'], DeletionMode::Soft, $this->admin);

        $this->expectException(ModelNotFoundException::class);
        SessionVisit::query()->lockForUpdate()->findOrFail($world['running']->id);
    }

    public function test_the_provisioner_never_creates_a_session_for_a_deleted_clinic(): void
    {
        $world = $this->clinicWorld();
        $template = ScheduleTemplate::factory()->forClinic($world['clinic'])->onDay('wednesday')->create();
        $date = Carbon::parse('next wednesday');

        $this->service()->delete($world['clinic'], DeletionMode::Permanent, $this->admin);

        try {
            app(SessionProvisioner::class)->ensureSessionFor($world['clinic'], $template, $date);
            $this->fail('A deleted clinic must not gain a session.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, SessionVisit::withTrashed()->where('clinic_id', $world['clinic']->id)->count());
        }
    }

    // ------------------------------------------------------------ impact

    public function test_the_impact_reports_the_numbers_and_what_is_happening_right_now(): void
    {
        $world = $this->clinicWorld();

        $impact = $this->service()->impactOf($world['clinic']);

        $this->assertSame([
            'Sessions' => 2,
            'Appointments' => 8,
            'Working-hours entries' => 2,
            'Staff accounts' => 2,
            'Patient records (the patients themselves are kept)' => 8,
        ], $impact->counts);

        $this->assertContains('1 session is running right now.', $impact->warnings);
        $this->assertContains('1 patient is in the room right now.', $impact->warnings);
        $this->assertContains('5 active appointments will disappear. Their patients are not notified.', $impact->warnings);
    }
}
