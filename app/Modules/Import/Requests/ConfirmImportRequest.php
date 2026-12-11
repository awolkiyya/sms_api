<?php

namespace App\Modules\Import\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmImportRequest extends FormRequest
{
    /**
     * Authorize the request.
     *
     * SYSTEM_ADMIN authorization must also be enforced
     * through route middleware or a policy.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Validation rules.
     */
    public function rules(): array
    {
        return [
            'confirmation' => [
                'required',
                'accepted',
            ],
        ];
    }

    /**
     * Validation messages.
     */
    public function messages(): array
    {
        return [
            'confirmation.required' =>
                'You must confirm the import before processing.',

            'confirmation.accepted' =>
                'You must accept the import confirmation.',
        ];
    }
}
