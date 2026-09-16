<?php

namespace Database\Seeders;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\Specialization;
use App\Models\User;
use App\Models\Visit;
use App\Services\Scheduling\SessionPlacement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->seedAdmin();

        $damascus = Governorate::query()
            ->where('code', 'Damascus')
            ->firstOrFail();

        $clinics = [
            $this->seedDoctorWithClinicAndSecretary(
                doctorName: 'عمر كشكة',
                doctorPhone: '0999777888',
                specializationName: 'عصبية',
                clinicAddress: 'الجسر الأبيض، شارع بغداد، بناء 12',
                secretaryName: 'نها العلي',
                secretaryPhone: '0912121212',
                secretaryPassword: '0123456789',
                governorate: $damascus,
                contactPhone: '0112223344',
                examinationFee: '50000.00',
            ),
            $this->seedDoctorWithClinicAndSecretary(
                doctorName: 'رامي باغ',
                doctorPhone: '0911122233',
                specializationName: 'عينية',
                clinicAddress: 'الجسر الأبيض، شارع النصر، بناء 8',
                secretaryName: 'منيرة الخطيب',
                secretaryPhone: '0999232323',
                secretaryPassword: '987654321',
                governorate: $damascus,
                contactPhone: '0115556677',
                examinationFee: '40000.00',
            ),
        ];

        foreach ($clinics as $clinic) {
            $this->seedClinicScheduleAndData($clinic);
        }
    }

    private function seedAdmin(): void
    {
        $admin = config('seeder.admin');

        if (! $admin['email'] || ! $admin['password']) {
            throw new RuntimeException(
                'SEED_ADMIN_EMAIL and SEED_ADMIN_PASSWORD must be set in .env before running db:seed.'
            );
        }

        User::query()->updateOrCreate(
            ['email' => $admin['email']],
            [
                'name' => $admin['name'] ?? 'MedLink Admin',
                'password' => $admin['password'],
            ],
        );
    }

    private function seedDoctorWithClinicAndSecretary(
        string $doctorName,
        string $doctorPhone,
        string $specializationName,
        string $clinicAddress,
        string $secretaryName,
        string $secretaryPhone,
        string $secretaryPassword,
        Governorate $governorate,
        string $contactPhone,
        string $examinationFee,
    ): Clinic {
        $specialization = Specialization::query()->firstOrCreate([
            'name' => $specializationName,
        ]);

        $doctor = Doctor::query()->updateOrCreate(
            ['phone' => $doctorPhone],
            [
                'full_name' => $doctorName,
                'specialization_id' => $specialization->id,
                'status' => 'active',
            ],
        );

        $clinic = Clinic::query()->updateOrCreate(
            ['doctor_id' => $doctor->id],
            [
                'governorate_id' => $governorate->id,
                'address_text' => $clinicAddress,
                'contact_phone' => $contactPhone,
                'timezone' => 'Asia/Damascus',
                'examination_fee' => $examinationFee,
                'patient_notes' => 'يرجى الحضور قبل الموعد بعشر دقائق وإحضار التقارير السابقة.',
                'show_phone_to_patients' => true,
                'allow_patient_time_selection' => false,
                'daily_booking_enabled' => true,
                'standard_appointment_duration_minutes' => 15,
                'advance_booking_window_days' => 7,
                'daily_booking_opens_minutes_before' => 90,
                'daily_booking_closes_minutes_before' => 30,
                'status' => 'active',
            ],
        );

        ClinicStaff::query()->updateOrCreate(
            ['clinic_id' => $clinic->id, 'phone' => $secretaryPhone],
            [
                'doctor_id' => $doctor->id,
                'role' => 'secretary',
                'full_name' => $secretaryName,
                'password' => $secretaryPassword,
                'status' => 'active',
            ],
        );

        return $clinic;
    }

    private function seedClinicScheduleAndData(Clinic $clinic): void
    {
        $sundayTemplate = ScheduleTemplate::query()->updateOrCreate(
            [
                'clinic_id' => $clinic->id,
                'day_of_week' => 'sunday',
                'start_time' => '09:00',
            ],
            [
                'end_time' => '13:00',
                'max_patients' => 20,
                'advance_booking_quota' => 12,
            ],
        );

        $tuesdayTemplate = ScheduleTemplate::query()->updateOrCreate(
            [
                'clinic_id' => $clinic->id,
                'day_of_week' => 'tuesday',
                'start_time' => '16:00',
            ],
            [
                'end_time' => '20:00',
                'max_patients' => 16,
                'advance_booking_quota' => 10,
            ],
        );

        $sundaySession = $this->materializeSession($clinic, $sundayTemplate, 'sunday');
        $tuesdaySession = $this->materializeSession($clinic, $tuesdayTemplate, 'tuesday');

        $staff = ClinicStaff::query()
            ->where('clinic_id', $clinic->id)
            ->where('role', 'secretary')
            ->where('status', 'active')
            ->firstOrFail();

        $patients = [
            [
                'phone' => '0999000001',
                'full_name' => 'سامر خليل',
                'date_of_birth' => '1988-04-12',
                'gender' => 'male',
                'status' => 'booked',
                'channel' => 'advance',
                'queue_number' => 1,
                'booked_by_staff_id' => null,
                'attendee_name' => null,
            ],
            [
                'phone' => '0999000002',
                'full_name' => 'رنا العلي',
                'date_of_birth' => null,
                'gender' => 'female',
                'status' => 'called',
                'channel' => 'daily',
                'queue_number' => 2,
                'booked_by_staff_id' => $staff->id,
                'attendee_name' => 'والدة المريضة',
            ],
            [
                'phone' => '0999000003',
                'full_name' => 'ليان محمود',
                'date_of_birth' => '1995-09-20',
                'gender' => 'female',
                'status' => 'in_progress',
                'channel' => 'advance',
                'queue_number' => 3,
                'booked_by_staff_id' => null,
                'attendee_name' => null,
            ],
            [
                'phone' => '0999000004',
                'full_name' => 'مازن درويش',
                'date_of_birth' => '1979-01-08',
                'gender' => 'male',
                'status' => 'deferred',
                'channel' => 'daily',
                'queue_number' => 4,
                'booked_by_staff_id' => $staff->id,
                'attendee_name' => null,
            ],
            [
                'phone' => '0999000005',
                'full_name' => 'هدى ياسين',
                'date_of_birth' => '1990-06-15',
                'gender' => 'female',
                'status' => 'completed',
                'channel' => 'advance',
                'queue_number' => 1,
                'booked_by_staff_id' => null,
                'attendee_name' => null,
            ],
            [
                'phone' => '0999000006',
                'full_name' => 'كريم حمود',
                'date_of_birth' => '1985-11-02',
                'gender' => 'male',
                'status' => 'no_show',
                'channel' => 'advance',
                'queue_number' => 2,
                'booked_by_staff_id' => null,
                'attendee_name' => null,
            ],
        ];

        foreach ($patients as $index => $data) {
            $patient = Patient::query()->updateOrCreate(
                ['phone' => $data['phone']],
                [
                    'full_name' => $data['full_name'],
                    'date_of_birth' => $data['date_of_birth'],
                    'gender' => $data['gender'],
                    'governorate_id' => $clinic->governorate_id,
                    'phone_verified_at' => now(),
                ],
            );

            $clinicPatient = ClinicPatient::query()->updateOrCreate(
                [
                    'clinic_id' => $clinic->id,
                    'patient_id' => $patient->id,
                ],
                [
                    'first_visit_at' => now()->subDays($index + 1),
                    'no_show_score' => 0,
                    'status' => 'active',
                ],
            );

            $session = $index < 4 ? $sundaySession : $tuesdaySession;
            $this->seedVisit(
                clinic: $clinic,
                session: $session,
                clinicPatient: $clinicPatient,
                staff: $data['booked_by_staff_id'] ? $staff : null,
                status: $data['status'],
                bookingChannel: $data['channel'],
                queueNumber: $data['queue_number'],
                attendeeName: $data['attendee_name'],
            );
        }
    }

    private function materializeSession(
        Clinic $clinic,
        ScheduleTemplate $template,
        string $dayOfWeek,
    ): SessionVisit {
        $date = CarbonImmutable::now($clinic->timezone)->next($dayOfWeek)->toDateString();

        return SessionVisit::query()->updateOrCreate(
            [
                'clinic_id' => $clinic->id,
                'session_date' => $date,
                'start_time' => $template->start_time,
            ],
            [
                'schedule_template_id' => $template->id,
                'end_time' => $template->end_time,
                'max_patients' => $template->max_patients,
                'advance_booking_quota' => $template->advance_booking_quota,
                'is_over_capacity' => false,
                'status' => 'open',
            ],
        );
    }

    private function seedVisit(
        Clinic $clinic,
        SessionVisit $session,
        ClinicPatient $clinicPatient,
        ?ClinicStaff $staff,
        string $status,
        string $bookingChannel,
        int $queueNumber,
        ?string $attendeeName,
    ): Visit {
        $bookedAt = CarbonImmutable::parse($session->session_date, $clinic->timezone)
            ->subDays(3)
            ->setTime(10, 0);

        $attributes = [
            'clinic_id' => $clinic->id,
            'session_visit_id' => $session->id,
            'clinic_patient_id' => $clinicPatient->id,
        ];

        $values = [
            'queue_number' => $queueNumber,
            // Demo visits are inserted directly rather than through
            // PositionClaimService (the sole authority on placement — see its
            // docblock), so sort_key must be derived here by the same
            // position * KEY_STEP rule it uses, or these rows become
            // invisible to SessionPlacementBuilder's claimed-key query
            // (whereNotNull('sort_key')) and their queue_number can be
            // reissued to a later booking, tripping the v_sv_qn_uq backstop.
            'sort_key' => $queueNumber * SessionPlacement::KEY_STEP,
            'status' => $status,
            'booked_at' => $bookedAt,
            'called_at' => in_array($status, ['called', 'in_progress', 'completed'], true)
                ? $bookedAt->addDays(3)->setTime(9, 15)
                : null,
            'checked_in_at' => in_array($status, ['called', 'in_progress', 'completed'], true)
                ? $bookedAt->addDays(3)->setTime(8, 50)
                : null,
            'started_at' => in_array($status, ['in_progress', 'completed'], true)
                ? $bookedAt->addDays(3)->setTime(9, 20)
                : null,
            'ended_at' => $status === 'completed'
                ? $bookedAt->addDays(3)->setTime(9, 35)
                : null,
            'cancellation_reason' => null,
            'booked_by_staff_id' => $staff?->id,
            'attendee_name' => $attendeeName,
            'booking_channel' => $bookingChannel,
            'is_over_capacity' => false,
        ];

        return Visit::query()->updateOrCreate($attributes, $values);
    }
}

// Demo credentials created by this seeder:
// Staff 1: 0912121212 / 0123456789
// Staff 2: 0999232323 / 987654321
// Patient phones: 0999000001 ... 0999000006
// Admin credentials remain in SEED_ADMIN_EMAIL / SEED_ADMIN_PASSWORD.
