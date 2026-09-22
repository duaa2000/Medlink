<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Clinic;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A clinic as seen by the public / a patient.
 *
 * Built as an explicit allowlist, never from the model's attributes. Internal
 * booking configuration — appointment duration, advance window, quotas,
 * capacity, the daily-window offsets, patient time selection — is staff-only and
 * must not leak here (PATIENT_API_DOCS §6.4).
 *
 * @mixin Clinic
 */
class PublicClinicResource extends JsonResource
{
    /**
     * The week as patients read it. Independent of the ENUM's declaration order.
     *
     * @var list<string>
     */
    private const WEEK_ORDER = [
        'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday',
    ];

    public function toArray(Request $request): array
    {
        return [
            'clinic_id' => $this->id,

            // Guarded like every other relation here (see the class docblock).
            // Callers that already carry the doctor at a higher level (the
            // discovery/profile resources) never eager-load it here and this
            // stays null — the field only fires where nothing else in the
            // payload names the doctor (e.g. a Visit's embedded clinic).
            'doctor' => $this->relationLoaded('doctor') && $this->doctor
                ? ['id' => $this->doctor->id, 'full_name' => $this->doctor->full_name]
                : null,

            'address' => [
                // Guarded like every other relation here. Unguarded, a caller
                // that forgot to eager-load would silently trigger one query per
                // clinic — cheap to miss on the profile endpoint, but the list
                // renders many clinics per page.
                'governorate' => $this->relationLoaded('governorate') && $this->governorate
                    ? new GovernorateResource($this->governorate)
                    : null,
                'text' => $this->address_text,
                'latitude' => $this->latitude,
                'longitude' => $this->longitude,
            ],

            // null means the clinic chose not to publish its number. The key is
            // always present so clients can distinguish "hidden" from "missing";
            // show_phone_to_patients itself is never exposed.
            'phone_number' => $this->show_phone_to_patients ? $this->contact_phone : null,

            // Mapped by hand rather than via ::collection() because each entry
            // needs the owning clinic to derive daily_booking_opening_time.
            //
            // Sorted here rather than in SQL: the day_of_week ENUM is declared
            // monday-first, so ORDER BY day_of_week would not produce the
            // Sunday-first week the contract specifies.
            'working_hours' => $this->relationLoaded('scheduleTemplates')
                ? $this->scheduleTemplates
                    // One composite key rather than sortBy()'s multi-column
                    // array form, which takes [key, direction] pairs and
                    // silently no-ops when handed bare closures.
                    ->sortBy(fn ($template) => sprintf(
                        '%d-%s',
                        array_search($template->day_of_week, self::WEEK_ORDER, true),
                        (string) $template->start_time,
                    ))
                    ->map(fn ($template) => new WorkingHoursResource($template, $this->resource))
                    ->values()
                    ->all()
                : [],

            // Subscription state, not opening hours and not today's capacity:
            // a subscribed clinic that is closed right now still reads true.
            'is_available' => $this->status === 'active' && $this->deleted_at === null,

            'notes' => $this->patient_notes,
            'examination_fee' => $this->examination_fee,
            'timezone' => $this->timezone,
        ];
    }
}
