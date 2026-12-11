<?php

namespace App\Modules\Import\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexImportRequest extends FormRequest
{
    /**
     * Authorize access.
     *
     * SYSTEM_ADMIN authorization should also be enforced
     * through the route middleware or policy.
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
            'search' => [
                'nullable',
                'string',
                'max:255',
            ],

            'annual_period_id' => [
                'nullable',
                'uuid',
                Rule::exists('annual_periods', 'id'),
            ],

            'import_type' => [
                'nullable',
                Rule::in([
                    'MASTER',
                    'PAID',
                ]),
            ],

            'import_mode' => [
                'nullable',
                Rule::in([
                    'FULL',
                    'INCREMENTAL',
                ]),
            ],

            'status' => [
                'nullable',
                Rule::in([
                    'VALIDATING',
                    'PREVIEW_READY',
                    'PROCESSING',
                    'COMPLETED',
                    'FAILED',
                    'CANCELLED',
                ]),
            ],

            'date_from' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'date_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],

            'sort_by' => [
                'nullable',
                Rule::in([
                    'created_at',
                    'updated_at',
                    'batch_number',
                    'total_rows',
                    'processed_rows',
                    'status',
                ]),
            ],

            'sort_direction' => [
                'nullable',
                Rule::in([
                    'asc',
                    'desc',
                ]),
            ],

            'page' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
        ];
    }

    /**
     * Validation messages.
     */
    public function messages(): array
    {
        return [
            'annual_period_id.uuid' =>
                'The selected annual period ID must be a valid UUID.',

            'annual_period_id.exists' =>
                'The selected annual period does not exist.',

            'import_type.in' =>
                'Import type must be MASTER or PAID.',

            'import_mode.in' =>
                'Import mode must be FULL or INCREMENTAL.',

            'status.in' =>
                'The selected import status is invalid.',

            'date_from.date_format' =>
                'The start date must use YYYY-MM-DD format.',

            'date_to.date_format' =>
                'The end date must use YYYY-MM-DD format.',

            'date_to.after_or_equal' =>
                'The end date must be on or after the start date.',

            'per_page.max' =>
                'You can retrieve a maximum of 100 records per page.',
        ];
    }
}
