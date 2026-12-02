<?php

namespace Tests\Feature\Deletion;

use App\Models\AdjustmentAffectedVisit;
use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\DeviceToken;
use App\Models\Doctor;
use App\Models\IdempotencyKey;
use App\Models\Notification;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A clinic with a row in every table the deletion cascade has to reach, in the
 * states that matter: a running session with a waiting, a late, a vacated, a gap
 * inserted and an in-the-room appointment; a completed session; staff who are
 * signed in; patient records, one shared with another clinic; notifications; a
 * postponement record; an idempotency key.
 *
 * Built with the same factories the rest of the suite uses, so the data is
 * realistic rather than hand-crafted to make the deletion look easy.
 */
trait BuildsClinicWorld
{
    use BuildsNotifications;

    /**
     * @return array{
     *     doctor: Doctor,
     *     clinic: Clinic,
     *     templates: list<ScheduleTemplate>,
     *     running: SessionVisit,
     *     completed: SessionVisit,
     *     visits: array<string, Visit>,
     *     staff: list<ClinicStaff>,
     *     bearers: list<string>,
     *     notifications: list<Notification>,
     * }
     */
    private function clinicWorld(?Doctor $doctor = null, ?Patient $sharedPatient = null): array
    {
        $doctor ??= Doctor::factory()->create();
        $clinic = Clinic::factory()->create(['doctor_id' => $doctor->id, 'address_text' => 'A clinic']);

        $templates = [
            ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')->create(),
            ScheduleTemplate::factory()->forClinic($clinic)->onDay('monday')->create(),
        ];

        $running = SessionVisit::factory()->fromTemplate($templates[0])->create(['actual_started_at' => now()->subMinutes(10)]);
        $completed = SessionVisit::factory()->fromTemplate($templates[1])->completed()->create();

        $shared = Visit::factory()->forSession($running)->forPatient($sharedPatient ?? Patient::factory()->create())->create();

        $visits = [
            'shared' => $shared,
            'waiting' => Visit::factory()->forSession($running)->create(),
            'late' => Visit::factory()->forSession($running)->deferred()->create(),
            'vacated' => Visit::factory()->forSession($running)->cancelled()->create(),
            'insertion' => Visit::factory()->forSession($running)->create(['queue_number' => null, 'sort_key' => 1500]),
            'in_the_room' => Visit::factory()->forSession($running)->placeReleased()->create(),
            'done' => Visit::factory()->forSession($completed)->completed()->create(),
            'no_show' => Visit::factory()->forSession($completed)->noShow()->create(),
        ];

        $adjustment = SessionAdjustment::factory()->forSession($running)->postponeSelected(now()->addDay()->toDateString())->create();
        AdjustmentAffectedVisit::query()->create(['session_adjustment_id' => $adjustment->id, 'visit_id' => $visits['waiting']->id]);

        $staff = [
            ClinicStaff::factory()->create(['clinic_id' => $clinic->id, 'doctor_id' => $doctor->id, 'role' => 'secretary']),
            ClinicStaff::factory()->create(['clinic_id' => $clinic->id, 'doctor_id' => $doctor->id, 'role' => 'doctor']),
        ];

        $bearers = [];
        foreach ($staff as $member) {
            $bearers[] = app(ApiTokenService::class)->issueFor($member, 'world', '127.0.0.1', ['*'])->accessToken;
            DeviceToken::factory()->ownedBy($member)->create();
        }

        $notifications = [
            $this->notification($clinic, patient: $visits['waiting']->clinicPatient->patient, visit: $visits['waiting']),
            $this->notification($clinic, staff: $staff[0]),
        ];

        IdempotencyKey::query()->create([
            'key' => 'k-'.$clinic->id,
            'endpoint' => 'staff.visits.store',
            'clinic_id' => $clinic->id,
            'actor_type' => 'staff',
            'actor_id' => $staff[0]->id,
            'request_hash' => str_repeat('a', 64),
            'response_status' => 201,
            'response_body' => ['ok' => true],
            'expires_at' => now()->addDay(),
        ]);

        return compact('doctor', 'clinic', 'templates', 'running', 'completed', 'visits', 'staff', 'bearers', 'notifications');
    }

    /**
     * Rows of the clinic, per table, counting trashed ones when asked to.
     *
     * @return array<string, int>
     */
    private function censusOf(Clinic $clinic, bool $includingTrashed): array
    {
        $scope = fn (string $model) => $includingTrashed ? $model::query()->withTrashed() : $model::query();
        $sessionIds = SessionVisit::query()->withTrashed()->where('clinic_id', $clinic->id)->pluck('id');
        $adjustmentIds = SessionAdjustment::query()->withTrashed()->whereIn('session_visit_id', $sessionIds)->pluck('id');

        return [
            'clinics' => $scope(Clinic::class)->whereKey($clinic->id)->count(),
            'schedule_templates' => $scope(ScheduleTemplate::class)->where('clinic_id', $clinic->id)->count(),
            'session_visits' => $scope(SessionVisit::class)->where('clinic_id', $clinic->id)->count(),
            'visits' => $scope(Visit::class)->where('clinic_id', $clinic->id)->count(),
            'clinic_patient' => $scope(ClinicPatient::class)->where('clinic_id', $clinic->id)->count(),
            'clinic_staff' => $scope(ClinicStaff::class)->where('clinic_id', $clinic->id)->count(),
            'notifications' => $scope(Notification::class)->where('clinic_id', $clinic->id)->count(),
            'session_adjustments' => $scope(SessionAdjustment::class)->whereIn('id', $adjustmentIds)->count(),
            'adjustment_affected_visits' => $scope(AdjustmentAffectedVisit::class)->whereIn('session_adjustment_id', $adjustmentIds)->count(),
            'idempotency_keys' => IdempotencyKey::query()->where('clinic_id', $clinic->id)->count(),
        ];
    }

    /**
     * Everything that identifies the clinic's rows and their last change, so a
     * test can prove another clinic was not touched by a single column.
     *
     * @return array<string, mixed>
     */
    private function fingerprintOf(Clinic $clinic): array
    {
        $rows = fn (string $model, string $column) => $model::query()->withTrashed()
            ->where($column, $clinic->id)->orderBy('id')->get()
            ->map(fn ($row) => [$row->getKey(), (string) $row->updated_at, (string) $row->deleted_at])->all();

        return [
            'clinic' => $rows(Clinic::class, 'id'),
            'templates' => $rows(ScheduleTemplate::class, 'clinic_id'),
            'sessions' => $rows(SessionVisit::class, 'clinic_id'),
            'visits' => $rows(Visit::class, 'clinic_id'),
            'links' => $rows(ClinicPatient::class, 'clinic_id'),
            'staff' => $rows(ClinicStaff::class, 'clinic_id'),
            'notifications' => $rows(Notification::class, 'clinic_id'),
            'tokens' => PersonalAccessToken::query()
                ->whereIn('tokenable_id', ClinicStaff::query()->withTrashed()->where('clinic_id', $clinic->id)->pluck('id'))
                ->pluck('id')->all(),
        ];
    }
}
