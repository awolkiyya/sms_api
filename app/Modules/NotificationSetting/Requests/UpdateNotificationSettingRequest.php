<?php

namespace App\Modules\NotificationSetting\Requests;

use App\Models\SmsNotificationSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateNotificationSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],

            'notification_type' => [
                'sometimes',
                'required',
                Rule::in([
                    'PAYMENT_REMINDER',
                    'PENALTY_NOTICE',
                ]),
            ],

            'timing_type' => [
                'sometimes',
                'required',
                Rule::in([
                    'BEFORE',
                    'AFTER',
                ]),
            ],

            'days_offset' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:365',
            ],

            'notification_times' => [
                'sometimes',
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
                $setting = $this->route('notification_setting')
                    ?? $this->route('notificationSetting');

                if (!$setting instanceof SmsNotificationSetting) {
                    return;
                }

                $type = $this->input(
                    'notification_type',
                    $setting->notification_type
                );

                $timing = $this->input(
                    'timing_type',
                    $setting->timing_type
                );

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
            },
        ];
    }
}
