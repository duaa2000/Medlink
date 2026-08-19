<?php

namespace Tests\Feature;

use App\Filament\Widgets\TodayOverviewWidget;
use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class TodayOverviewWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_appointments_today_counts_a_valid_active_visit(): void
    {
        $sessionVisit = $this->makeSessionVisitForToday();
        $this->makeVisit($sessionVisit, queueNumber: 1, status: 'booked');

        $this->assertSame(1, $this->activeAppointmentsTodayStat());
    }

    public function test_active_appointments_today_excludes_a_cancelled_visit(): void
    {
        $sessionVisit = $this->makeSessionVisitForToday();
        $this->makeVisit($sessionVisit, queueNumber: 1, status: 'booked');
        $this->makeVisit($sessionVisit, queueNumber: 2, status: 'cancelled');

        $this->assertSame(1, $this->activeAppointmentsTodayStat());
    }

    public function test_active_appointments_today_excludes_a_soft_deleted_visit(): void
    {
        $sessionVisit = $this->makeSessionVisitForToday();
        $this->makeVisit($sessionVisit, queueNumber: 1, status: 'booked');
        $deleted = $this->makeVisit($sessionVisit, queueNumber: 2, status: 'booked');
        $deleted->delete();

        $this->assertSame(1, $this->activeAppointmentsTodayStat());
    }

    private function activeAppointmentsTodayStat(): int
    {
        $widget = new TodayOverviewWidget();
        $stats = (new ReflectionMethod($widget, 'getStats'))->invoke($widget);

        foreach ($stats as $stat) {
            if ($stat->getLabel() === 'Active Appointments Today') {
                return (int) $stat->getValue();
            }
        }

        $this->fail('Active Appointments Today stat not found.');
    }

    private function makeSessionVisitForToday(): SessionVisit
    {
        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Test',
            'phone' => '+963900000900',
        ]);

        $clinic = Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'address_text' => 'Test Clinic',
            'status' => 'active',
        ]);

        return SessionVisit::query()->create([
            'clinic_id' => $clinic->id,
            'session_date' => today(),
            'start_time' => '09:00',
            'end_time' => '13:00',
            'max_patients' => 20,
            'status' => 'open',
        ]);
    }

    private function makeVisit(SessionVisit $sessionVisit, int $queueNumber, string $status): Visit
    {
        $patient = Patient::factory()->create();

        $clinicPatient = ClinicPatient::query()->create([
            'clinic_id' => $sessionVisit->clinic_id,
            'patient_id' => $patient->id,
        ]);

        return Visit::query()->create([
            'clinic_id' => $sessionVisit->clinic_id,
            'session_visit_id' => $sessionVisit->id,
            'clinic_patient_id' => $clinicPatient->id,
            'queue_number' => $queueNumber,
            'status' => $status,
            'booked_at' => now(),
            'booking_channel' => 'advance',
        ]);
    }
}
