<?php

namespace App\Modules\Trader\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexTraderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],

            'annual_period_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:annual_periods,id',
            ],

            'payment_status' => [
                'sometimes',
                'nullable',
                Rule::in(['PAID', 'UNPAID']),
            ],

            'registration_status' => [
                'sometimes',
                'nullable',
                Rule::in(['ACTIVE', 'REMOVED']),
            ],

            'sort_by' => [
                'sometimes',
                'nullable',
                Rule::in([
                    'tin',
                    'business_name',
                    'owner_name',
                    'phone_number',
                    'last_imported_at',
                    'created_at',
                ]),
            ],

            'sort_direction' => [
                'sometimes',
                'nullable',
                Rule::in(['asc', 'desc']),
            ],

            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ];
    }
}
