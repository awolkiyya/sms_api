<?php

namespace App\Modules\AnnualPeriod\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAnnualPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Support both Laravel resource parameter naming conventions.
        $annualPeriod = $this->route('annualPeriod')
            ?? $this->route('annual_period');

        $periodId = is_object($annualPeriod)
            ? $annualPeriod->getKey()
            : $annualPeriod;

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],

            'year' => [
                'sometimes',
                'required',
                'integer',
                'min:2000',
                'max:9999',
                Rule::unique('annual_periods', 'year')->ignore($periodId),
            ],

            'start_date' => [
                'sometimes',
                'required',
                'date',
            ],

            'end_date' => [
                'sometimes',
                'required',
                'date',
                'after_or_equal:start_date',
            ],

            'description' => [
                'sometimes',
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
