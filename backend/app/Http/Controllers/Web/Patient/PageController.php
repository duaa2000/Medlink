<?php

namespace App\Http\Controllers\Web\Patient;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\Visit;
use Illuminate\View\View;

/**
 * Thin, view-only routes for the patient Blade pages that follow login.
 *
 * Every one of these renders a shell only — no query, no Service call, no
 * business decision. All page data (doctor search, availability, the visit
 * itself, profile fields) is fetched client-side from patient/api/* after
 * the page loads, so this controller never duplicates what
 * Api\V1\Patient\* already does.
 */
class PageController extends Controller
{
    /**
     * Booking screen (design 1d). The clinic id seeds the page; availability
     * and the booking itself are fetched/submitted client-side. The doctor
     * name and address are loaded here only for the page header — pure
     * presentation, not a booking decision.
     */
    public function book(Clinic $clinic): View
    {
        $this->authorize('view', $clinic);

        $clinic->loadMissing(['doctor', 'governorate']);

        return view('patient.booking.create', ['clinic' => $clinic]);
    }

    /**
     * Booking-confirmed screen (design 1e). The visit id seeds the page;
     * the visit itself (queue_number, expected_time, ...) is fetched
     * client-side. Ownership is still checked here, via the same VisitPolicy
     * the JSON endpoints use, so a patient can never even load the shell for
     * someone else's appointment.
     */
    public function confirmed(Visit $visit): View
    {
        $this->authorize('view', $visit);

        return view('patient.booking.confirmed', ['visitId' => $visit->id]);
    }

    /**
     * Live queue screen (design 1f). Same ownership check as confirmed().
     */
    public function queue(Visit $visit): View
    {
        $this->authorize('view', $visit);

        return view('patient.queue.show', ['visitId' => $visit->id]);
    }

    /**
     * "تتبع دوري" nav destination with no visit id in hand yet. Renders a
     * shell that asks patient/api/visits (client-side) for the patient's own
     * active appointment and forwards to its queue page — or shows an empty
     * state if there is none. No query happens here: this stays a shell for
     * the same reason every other page in this controller does.
     */
    public function track(): View
    {
        return view('patient.track');
    }

    /**
     * Profile screen (design 1g).
     */
    public function profile(): View
    {
        return view('patient.profile.edit');
    }

    /**
     * Notifications history. Data comes from patient/api/notifications.
     */
    public function notifications(): View
    {
        return view('patient.notifications.index');
    }
}
