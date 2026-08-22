<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class ListSessionVisitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewQueue', $this->route('sessionVisit')) ?? false;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:booked,called,in_progress,completed,no_show,cancelled,deferred'],
            'include_cancelled' => ['nullable', 'boolean'],
        ];
    }
}
