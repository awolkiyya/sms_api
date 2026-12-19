<?php

namespace App\Modules\Trader\Requests;

use App\Models\AnnualTraderLicense;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class IndexAnnualTraderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'search' => is_string($this->search)
                ? trim($this->search)
                : $this->search,
        ]);
    }

    public function rules(): array
    {
        return [
            'annual_period_id' => [
                'required',
                'uuid',
                'exists:annual_periods,id',
            ],

            'search' => [
                'nullable',
                'string',
                'max:150',
            ],

            'payment_status' => [
                'nullable',
                'string',
                'in:' . AnnualTraderLicense::PAYMENT_PAID
                    . ',' . AnnualTraderLicense::PAYMENT_UNPAID,
            ],

            'renewal_status' => [
                'nullable',
                'string',
                'in:' . AnnualTraderLicense::RENEWAL_RENEWED
                    . ',' . AnnualTraderLicense::RENEWAL_NOT_RENEWED,
            ],

            'min_license_count' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'max_license_count' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],

            'cursor' => [
                'nullable',
                'string',
                'max:2048',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $min = $this->input('min_license_count');
                $max = $this->input('max_license_count');

                if (
                    $min !== null &&
                    $max !== null &&
                    (int) $min > (int) $max
                ) {
                    $validator->errors()->add(
                        'max_license_count',
                        'Maximum license count must be greater than or equal to minimum license count.'
                    );
                }
            },
        ];
    }
}
