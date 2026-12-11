<?php

namespace App\Modules\AnnualPeriod\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAnnualPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'year' => [
                'required',
                'integer',
                'min:2000',
                'max:9999',
                'unique:annual_periods,year',
            ],

            'start_date' => [
                'required',
                'date',
            ],

            'end_date' => [
                'required',
                'date',
                'after_or_equal:start_date',
            ],

            'description' => [
                'nullable',
                'string',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'year.unique' => 'An annual period already exists for this year.',
            'end_date.after_or_equal' => 'The payment deadline must be on or after the start date.',
        ];
    }
}
