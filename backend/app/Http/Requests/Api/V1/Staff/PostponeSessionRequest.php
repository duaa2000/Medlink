<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Models\SessionVisit;
use Illuminate\Foundation\Http\FormRequest;

/**
 * STAFF_API_DOCS.md §7.7 — postpone one appointment or a range of them.
 *
 * The source session comes from the route, so it is not accepted in the body:
 * a mismatch between the two would be ambiguous, and the route is what the
 * policy authorized against. The **target** session does arrive in the body,
 * and validation only proves it exists — that it belongs to the caller's
 * clinic is an authorization question, settled server-side in
 * PostponementService (CLAUDE.md §9: a valid id is not an authorized id).
 */
class PostponeSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $session = $this->route('sessionVisit');

        if (! $session instanceof SessionVisit) {
            return false;
        }

        return $this->user()?->can('adjust', $session) ?? false;
    }

    public function rules(): array
    {
        // The presence of target_session_id is the same-day / different-day
        // discriminator (§7.7), which is why the two time fields below are
        // conditioned on its absence rather than on a second mode flag.
        $sameDay = ! $this->filled('target_session_id');

        return [
            'mode' => ['required', 'in:single,group'],

            'visit_id' => ['required_if:mode,single', 'integer', 'min:1'],

            'from_time' => ['required_if:mode,group', 'date_format:H:i'],
            'to_time' => ['nullable', 'date_format:H:i', 'after:from_time'],

            'target_session_id' => ['nullable', 'integer', 'min:1', 'exists:session_visits,id'],

            // Required for a same-day single move: without a target time there
            // is nothing to say where the patient goes. Optional for a
            // different-day move, where the target session's own placement
            // decides when none is given.
            'target_time' => [$sameDay && $this->input('mode') === 'single' ? 'required' : 'nullable', 'date_format:H:i'],

            'shift_minutes' => $sameDay
                ? ['required_if:mode,group', 'integer', 'min:1']
                : ['prohibited'],

            'confirm' => ['sometimes', 'boolean'],

            // §18.4 — only meaningful for the different-day path, where a real
            // booking is created in the target and may exceed its capacity.
            'confirm_over_capacity' => ['sometimes', 'boolean'],

            // §8.4a (v7, proposed) — same-day path only: accepts the
            // alternative proposed when target_time/shift_minutes has been
            // overtaken by schedule drift.
            'confirm_schedule_drift' => ['sometimes', 'boolean'],

            // The `placement_time` the confirmation was shown for; the
            // confirmation is honoured only if the outcome is still that one.
            'confirmed_placement_time' => ['nullable', 'date'],

            // Spec §7.7 — different-day path only, where a real Advance
            // booking is created in the target and may exceed its quota.
            'confirm_advance_quota' => ['sometimes', 'boolean'],

            // Nothing about placement, numbering or capacity state is
            // client-supplied. Rejected rather than ignored so a client that
            // tries learns immediately (CLAUDE.md §9).
            'session_visit_id' => ['prohibited'],
            'queue_number' => ['prohibited'],
            'sort_key' => ['prohibited'],
            'booking_channel' => ['prohibited'],
            'is_over_capacity' => ['prohibited'],
        ];
    }
}
