<?php

namespace App\Http\Requests\Api\V1\Patient;

use Illuminate\Foundation\Http\FormRequest;

class ListVisitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Statuses a patient may see and filter by.
     *
     * `deferred` is included: Scheduling Spec §10 defines it as "turn passed,
     * patient present and waiting", which is very much an active appointment —
     * the patient is at the clinic.
     *
     * `completed`, `no_show` and `cancelled` are deliberately absent. This
     * endpoint is the patient's active-appointments list, not an appointment
     * history, and no history endpoint has been approved. Passing one of them is
     * a 422 rather than a silently empty result, so a client is told plainly that
     * the value is not part of this contract.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = ['booked', 'called', 'in_progress', 'deferred'];

    /**
     * The same four states in the vocabulary a patient is allowed to see.
     *
     * `deferred` is a staff-facing internal term and must never reach a patient
     * (CLAUDE.md §6; PATIENT_API_DOCS §9). Patients see `late`, which describes
     * the same state — turn passed, patient present and waiting — without
     * exposing the internal enum.
     *
     * @var list<string>
     */
    public const PATIENT_STATUSES = ['booked', 'called', 'in_progress', 'late'];

    /**
     * Patient-facing status value → the internal enum it filters on.
     *
     * @var array<string, string>
     */
    private const STATUS_ALIASES = ['late' => 'deferred'];

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:'.implode(',', self::PATIENT_STATUSES)],
            'scope' => ['nullable', 'in:upcoming,past'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
        ];
    }

    /**
     * The requested status translated into the internal enum, or null when the
     * caller did not filter.
     */
    public function internalStatus(): ?string
    {
        $status = $this->validated()['status'] ?? null;

        if ($status === null) {
            return null;
        }

        return self::STATUS_ALIASES[$status] ?? $status;
    }
}
