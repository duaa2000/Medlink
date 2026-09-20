<?php

namespace Tests\Feature\Authorization;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use App\Policies\ClinicPatientPolicy;
use App\Policies\ClinicPolicy;
use App\Policies\ClinicStaffPolicy;
use App\Policies\DoctorPolicy;
use App\Policies\ScheduleTemplatePolicy;
use App\Policies\SessionVisitPolicy;
use App\Policies\VisitPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Guards the dual-context authorization boundary.
 *
 * Clinic, Visit, ClinicPatient and ScheduleTemplate are reachable from BOTH the
 * Filament admin panel (web guard, User) and the v1 API (patient/staff sanctum
 * guards). Adding API policies to models the panel previously accessed with no
 * policy at all silently revoked admin access — a regression the Filament suite
 * caught. These tests state the intended rule directly so it cannot recur.
 */
class PolicyRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_governed_model_resolves_its_policy(): void
    {
        $expected = [
            Clinic::class => ClinicPolicy::class,
            ClinicPatient::class => ClinicPatientPolicy::class,
            ClinicStaff::class => ClinicStaffPolicy::class,
            Doctor::class => DoctorPolicy::class,
            ScheduleTemplate::class => ScheduleTemplatePolicy::class,
            SessionVisit::class => SessionVisitPolicy::class,
            Visit::class => VisitPolicy::class,
        ];

        foreach ($expected as $model => $policy) {
            $this->assertInstanceOf($policy, Gate::getPolicyFor($model));
        }
    }

    public function test_a_system_admin_keeps_full_access_to_panel_managed_models(): void
    {
        $admin = User::factory()->create();
        $clinic = Clinic::factory()->create();
        $session = SessionVisit::factory()->forClinic($clinic)->create();
        $visit = Visit::factory()->forSession($session)->create();
        $clinicPatient = ClinicPatient::factory()->forClinic($clinic)->create();

        $this->assertTrue($admin->can('view', $clinic));
        $this->assertTrue($admin->can('update', $clinic));
        $this->assertTrue($admin->can('view', $visit));
        $this->assertTrue($admin->can('view', $clinicPatient));
        $this->assertTrue($admin->can('view', $session));
        $this->assertTrue($admin->can('viewAny', [ClinicPatient::class, $clinic]));
    }

    public function test_the_filament_only_policies_reject_api_principals(): void
    {
        $patient = Patient::factory()->create();
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $doctor = Doctor::factory()->create();

        foreach ([$patient, $staff] as $actor) {
            $this->assertFalse($actor->can('viewAny', Doctor::class));
            $this->assertFalse($actor->can('update', $doctor));
            $this->assertFalse($actor->can('create', ClinicStaff::class));
        }
    }

    public function test_a_staff_member_is_confined_to_their_own_clinic(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $foreign = Clinic::factory()->create();

        $this->assertTrue($staff->can('view', $staff->clinic));
        $this->assertTrue($staff->can('update', $staff->clinic));
        $this->assertFalse($staff->can('view', $foreign));
        $this->assertFalse($staff->can('update', $foreign));
    }

    public function test_an_inactive_staff_member_authorizes_nothing(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'inactive']);

        $this->assertFalse($staff->can('view', $staff->clinic));
        $this->assertFalse($staff->can('update', $staff->clinic));
    }

    /**
     * Replaces an earlier case asserting booking creation was denied to
     * everyone. It is now built (Spec §4), so what matters is the clinic
     * boundary: staff may book into their own clinic and nowhere else.
     *
     * A patient carries no clinic, so the policy admits them and the session
     * they name settles reachability inside BookingService, under the lock.
     */
    public function test_staff_may_only_create_a_booking_at_their_own_clinic(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $otherClinic = Clinic::factory()->create(['status' => 'active']);

        $this->assertTrue($staff->can('create', [Visit::class, $staff->clinic]));
        $this->assertFalse($staff->can('create', [Visit::class, $otherClinic]));
    }

    public function test_an_inactive_staff_member_cannot_create_a_booking(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'inactive']);

        $this->assertFalse($staff->can('create', [Visit::class, $staff->clinic]));
    }

    public function test_a_patient_may_attempt_a_booking(): void
    {
        $patient = Patient::factory()->create();

        $this->assertTrue($patient->can('create', Visit::class));
    }

    /**
     * Postponement is authorized by clinic scope since §7.7 contracted it.
     * Whether a *particular* postponement is legal is a domain rule the
     * service enforces, not an authorization question.
     */
    public function test_session_adjustment_is_allowed_within_the_staff_members_clinic(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->assertTrue($staff->can('adjust', $session));
    }

    public function test_session_adjustment_is_denied_across_clinics(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $foreign = SessionVisit::factory()->create();

        $this->assertFalse($staff->can('adjust', $foreign));
    }

    public function test_a_patient_may_view_only_their_own_appointment(): void
    {
        $mine = Patient::factory()->create();
        $theirs = Patient::factory()->create();
        $session = SessionVisit::factory()->create();

        $ownVisit = Visit::factory()->forSession($session)->forPatient($mine)->create();
        $otherVisit = Visit::factory()->forSession($session)->forPatient($theirs)->create();

        $this->assertTrue($mine->can('view', $ownVisit->load('clinicPatient')));
        $this->assertFalse($mine->can('view', $otherVisit->load('clinicPatient')));
        $this->assertFalse($mine->can('updateStatus', $ownVisit));
        $this->assertFalse($mine->can('examineNow', $ownVisit));
    }

    public function test_a_patient_cannot_view_an_unsubscribed_clinic(): void
    {
        $patient = Patient::factory()->create();

        $this->assertTrue($patient->can('view', Clinic::factory()->create(['status' => 'active'])));
        $this->assertFalse($patient->can('view', Clinic::factory()->create(['status' => 'inactive'])));
    }
}
