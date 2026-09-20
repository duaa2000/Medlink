<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class UpdateVisitStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateStatus', $this->route('visit')) ?? false;
    }

    public function rules(): array
    {
        return [
            // `booked` cannot be re-set, and `cancelled` has its own endpoint.
            //
            // `called` and `in_progress` are not settable here. There is no
            // "call" step in the operational flow any more, and `in_progress`
            // is reachable only through POST .../visits/{visit}/examine-now,
            // which enforces the single-current-patient invariant this
            // generic endpoint cannot (it locks only the target row, not the
            // session).
            //
            // `deferred` means "turn passed, patient present and waiting"
            // (Scheduling Spec §10). It never moves the patient to the end of the
            // queue, never changes their number, and never auto-marks a no-show.
            'status' => ['required', 'in:completed,no_show,deferred'],
        ];
    }
}
