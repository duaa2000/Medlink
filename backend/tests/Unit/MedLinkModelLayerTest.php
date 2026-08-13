<?php

namespace Tests\Unit;

use App\Models\AdjustmentAffectedVisit;
use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\Notification;
use App\Models\OtpCode;
use App\Models\Patient;
use App\Models\RefreshToken;
use App\Models\ScheduleTemplate;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Specialization;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Tests\TestCase;

class MedLinkModelLayerTest extends TestCase
{
    public function test_critical_relationships_are_defined(): void
    {
        $governorate = new Governorate();

        $this->assertInstanceOf(HasMany::class, $governorate->clinics());
        $this->assertInstanceOf(Clinic::class, $governorate->clinics()->getRelated());

        $this->assertInstanceOf(BelongsTo::class, (new Doctor())->specialization());
        $this->assertInstanceOf(Specialization::class, (new Doctor())->specialization()->getRelated());

        $this->assertInstanceOf(BelongsTo::class, (new Visit())->sessionVisit());
        $this->assertInstanceOf(SessionVisit::class, (new Visit())->sessionVisit()->getRelated());

        $this->assertInstanceOf(BelongsTo::class, (new Notification())->patient());
        $this->assertInstanceOf(Patient::class, (new Notification())->patient()->getRelated());

        $this->assertInstanceOf(BelongsTo::class, (new RefreshToken())->lastAccessToken());
    }

    public function test_soft_deletes_only_on_schema_models(): void
    {
        $withSoftDeletes = [
            Specialization::class,
            Doctor::class,
            Clinic::class,
            ClinicStaff::class,
            Patient::class,
            ScheduleTemplate::class,
            SessionVisit::class,
            ClinicPatient::class,
            Visit::class,
            SessionAdjustment::class,
            AdjustmentAffectedVisit::class,
            Notification::class,
        ];

        $withoutSoftDeletes = [
            Governorate::class,
            OtpCode::class,
            RefreshToken::class,
        ];

        foreach ($withSoftDeletes as $class) {
            $this->assertContains(SoftDeletes::class, $this->usesTraits($class));
        }

        foreach ($withoutSoftDeletes as $class) {
            $this->assertNotContains(SoftDeletes::class, $this->usesTraits($class));
        }
    }

    public function test_key_casts_are_correct(): void
    {
        $this->assertSame('boolean', (new Clinic())->getCasts()['daily_booking_enabled']);
        $this->assertSame('boolean', (new ClinicStaff())->getCasts()['is_active']);
        $this->assertSame('date', (new Patient())->getCasts()['date_of_birth']);
        $this->assertSame('datetime', (new Notification())->getCasts()['requested_at']);
        $this->assertSame('decimal:2', (new ClinicPatient())->getCasts()['no_show_score']);
        $this->assertSame('hashed', (new ClinicStaff())->getCasts()['password']);
    }

    public function test_authenticatable_staff_and_patient_use_sanctum_tokens(): void
    {
        $this->assertTrue(is_subclass_of(ClinicStaff::class, Authenticatable::class));
        $this->assertTrue(is_subclass_of(Patient::class, Authenticatable::class));

        $this->assertContains(HasApiTokens::class, $this->usesTraits(ClinicStaff::class));
        $this->assertContains(HasApiTokens::class, $this->usesTraits(Patient::class));
    }

    private function usesTraits(string $class): array
    {
        $traits = class_uses($class) ?: [];

        foreach (class_parents($class) as $parent) {
            $traits = array_merge($traits, class_uses($parent) ?: []);
        }

        return array_keys($traits);
    }
}
