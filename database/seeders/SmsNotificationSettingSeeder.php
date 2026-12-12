<?php

namespace Database\Seeders;

use App\Models\SmsNotificationSetting;
use Illuminate\Database\Seeder;

class SmsNotificationSettingSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            [
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 10,
                'name' => 'Payment reminder - 10 days before',
                'notification_times' => ['08:00'],
                'is_enabled' => true,
                'sort_order' => 1,
            ],
            [
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 5,
                'name' => 'Payment reminder - 5 days before',
                'notification_times' => ['08:00', '17:00'],
                'is_enabled' => true,
                'sort_order' => 2,
            ],
            [
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 1,
                'name' => 'Payment reminder - 1 day before',
                'notification_times' => ['08:00', '12:00', '17:00'],
                'is_enabled' => true,
                'sort_order' => 3,
            ],
            [
                'notification_type' => 'PENALTY_NOTICE',
                'timing_type' => 'AFTER',
                'days_offset' => 1,
                'name' => 'Penalty notice - 1 day after',
                'notification_times' => ['09:00'],
                'is_enabled' => true,
                'sort_order' => 4,
            ],
        ];

        foreach ($settings as $setting) {
            SmsNotificationSetting::query()->updateOrCreate(
                [
                    'notification_type' => $setting['notification_type'],
                    'timing_type' => $setting['timing_type'],
                    'days_offset' => $setting['days_offset'],
                ],
                [
                    'name' => $setting['name'],
                    'notification_times' => $setting['notification_times'],
                    'is_enabled' => $setting['is_enabled'],
                    'sort_order' => $setting['sort_order'],
                ]
            );
        }
    }
}
