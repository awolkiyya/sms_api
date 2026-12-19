<?php

namespace App\Modules\Trader\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class IndexTraderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */

            'search' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],

            /*
            |--------------------------------------------------------------------------
            | License Count Filters
            |--------------------------------------------------------------------------
            */

            'min_license_count' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
            ],

            'max_license_count' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
            ],

            /*
            |--------------------------------------------------------------------------
            | Annual License Filters
            |--------------------------------------------------------------------------
            */

            'annual_period_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:annual_periods,id',
            ],

            'payment_status' => [
                'sometimes',
                'nullable',
                Rule::in([
                    'PAID',
                    'UNPAID',
                ]),
            ],

            /*
            |--------------------------------------------------------------------------
            | Sorting
            |--------------------------------------------------------------------------
            |
            | Only columns belonging to the traders table.
            |
            */

            'sort_by' => [
                'sometimes',
                'nullable',
                Rule::in([
                    'tin',
                    'owner_name',
                    'phone_number',
                    'last_imported_at',
                    'created_at',
                ]),
            ],

            'sort_direction' => [
                'sometimes',
                'nullable',
                Rule::in([
                    'asc',
                    'desc',
                ]),
            ],

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:100',
            ],

            'cursor' => [
                'sometimes',
                'nullable',
                'string',
            ],

            'page' => [
                'sometimes',
                'integer',
                'min:1',
            ],
        ];
    }

    /**
     * Validate the license count range.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $min = $this->input('min_license_count');
                $max = $this->input('max_license_count');

                if (
                    $min !== null &&
                    $max !== null &&
                    is_numeric($min) &&
                    is_numeric($max) &&
                    (int) $max < (int) $min
                ) {
                    $validator->errors()->add(
                        'max_license_count',
                        'The maximum license count must be greater than or equal to the minimum license count.'
                    );
                }
            },
        ];
    }
}
