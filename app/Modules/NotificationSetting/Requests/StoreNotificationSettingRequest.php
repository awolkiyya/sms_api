<?php

namespace App\Modules\NotificationSetting\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreNotificationSettingRequest extends FormRequest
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

            'notification_type' => [
                'required',
                Rule::in([
                    'PAYMENT_REMINDER',
                    'PENALTY_NOTICE',
                ]),
            ],

            'timing_type' => [
                'required',
                Rule::in([
                    'BEFORE',
                    'AFTER',
                ]),
            ],

            'days_offset' => [
                'required',
                'integer',
                'min:1',
                'max:365',
            ],

            'notification_times' => [
                'required',
                'array',
                'min:1',
                'max:10',
            ],

            'notification_times.*' => [
                'required',
                'string',
                'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/',
                'distinct:strict',
            ],

            'is_enabled' => [
                'sometimes',
                'boolean',
            ],

            'sort_order' => [
                'sometimes',
                'integer',
                'min:0',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $this->validateTimingType($validator);
            },
        ];
    }

    private function validateTimingType(Validator $validator): void
    {
        $type = $this->input('notification_type');
        $timing = $this->input('timing_type');

        if ($type === 'PAYMENT_REMINDER' && $timing !== 'BEFORE') {
            $validator->errors()->add(
                'timing_type',
                'Payment reminders must be scheduled before the payment deadline.'
            );
        }

        if ($type === 'PENALTY_NOTICE' && $timing !== 'AFTER') {
            $validator->errors()->add(
                'timing_type',
                'Penalty notices must be scheduled after the payment deadline.'
            );
        }
    }
}
