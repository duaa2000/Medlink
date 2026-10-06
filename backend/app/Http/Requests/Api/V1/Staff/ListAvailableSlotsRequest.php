<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Scheduling Spec v12 §8.4 — the times an employee may choose from when adding
 * a patient.
 *
 * Authorized by the very ability the booking itself needs: whoever may add an
 * appointment to this clinic's session may see where it could go. The session
 * comes from the route; there is nothing in the body to validate.
 */
class ListAvailableSlotsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $session = $this->route('sessionVisit');

        if (! $session instanceof SessionVisit) {
            return false;
        }

        return $this->user()?->can('create', [Visit::class, $session->clinic]) ?? false;
    }

    public function rules(): array
    {
        return [];
    }
}
