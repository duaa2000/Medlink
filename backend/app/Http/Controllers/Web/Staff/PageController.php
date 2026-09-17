<?php

namespace App\Http\Controllers\Web\Staff;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\ScheduleTemplate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Thin, view-only routes for the clinic-staff Blade pages that follow login.
 *
 * Every one of these renders a shell only — no query, no Service call, no
 * business decision. All page data (the day's session, its queue, capacity,
 * settings, weekly templates, notifications) is fetched client-side from
 * staff/api/* after the page loads, so this controller never duplicates what
 * Api\V1\Staff\* already does.
 *
 * What it does do is authorize. Each action re-checks the actor against the
 * same policies the JSON endpoints use, so an inactive or soft-deleted staff
 * member holding a live session cookie cannot even load the shell — rather
 * than loading a full interface whose every request then fails.
 */
class PageController extends Controller
{
    /**
     * Today's queue and the Start action (designs 1b/1c/1d). Which of the
     * three states renders is decided client-side from the session payload's
     * `is_started` / `can_start` / `booked_count` — never from the browser
     * clock (STAFF_API_DOCS.md §7.8).
     */
    public function dashboard(): View
    {
        return view('staff.dashboard', $this->clinicContext());
    }

    /**
     * Add a walk-in or phone booking (design 1e).
     */
    public function addPatient(): View
    {
        return view('staff.patients.create', $this->clinicContext());
    }

    /**
     * The day's appointment table, any date (design 1f).
     */
    public function schedule(): View
    {
        return view('staff.schedule.index', $this->clinicContext());
    }

    /**
     * Postponement — one appointment or a group (design 1g).
     */
    public function postpone(): View
    {
        return view('staff.postpone.index', $this->clinicContext());
    }

    /**
     * Clinic configuration, step 1 of 2 (design 1h).
     */
    public function settings(): View
    {
        $context = $this->clinicContext();

        $this->authorize('update', $context['clinic']);

        return view('staff.settings.edit', $context);
    }

    /**
     * Weekly working hours and capacity, step 2 of 2 (design 1i).
     */
    public function scheduleTemplates(): View
    {
        $context = $this->clinicContext();

        $this->authorize('viewAny', [ScheduleTemplate::class, $context['clinic']]);

        return view('staff.schedule-templates.edit', $context);
    }

    /**
     * The acting staff member's own clinic, authorized through ClinicPolicy.
     *
     * `view` here is the active-staff-of-this-clinic check in
     * Policies\Concerns\ScopesToClinic — clinic match, status active, not
     * soft-deleted. The clinic itself is passed to the view for presentation
     * only (its id and timezone seed the page for the JSON client); nothing
     * on this object is a scheduling input.
     *
     * @return array{clinic: Clinic, staff: ClinicStaff}
     */
    private function clinicContext(): array
    {
        $staff = Auth::guard('staff_web')->user();
        $clinic = $staff?->clinic;

        if ($clinic === null) {
            // A staff row always has a clinic (clinic_staff.clinic_id is NOT
            // NULL), so this is a soft-deleted clinic rather than a missing
            // one. Refusing beats rendering a portal with no clinic behind it.
            throw new AuthorizationException;
        }

        $this->authorize('view', $clinic);

        return ['clinic' => $clinic, 'staff' => $staff];
    }
}
