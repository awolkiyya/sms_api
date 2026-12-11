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
                'name' => 'Payment reminder - 10 days before',
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 10,
                'is_enabled' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'Payment reminder - 5 days before',
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 5,
                'is_enabled' => true,
                'sort_order' => 2,
            ],
            [
                'name' => 'Payment reminder - 3 days before',
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 3,
                'is_enabled' => true,
                'sort_order' => 3,
            ],
            [
                'name' => 'Payment reminder - 1 day before',
                'notification_type' => 'PAYMENT_REMINDER',
                'timing_type' => 'BEFORE',
                'days_offset' => 1,
                'is_enabled' => true,
                'sort_order' => 4,
            ],
            [
                'name' => 'Penalty notice - 1 day after',
                'notification_type' => 'PENALTY_NOTICE',
                'timing_type' => 'AFTER',
                'days_offset' => 1,
                'is_enabled' => false,
                'sort_order' => 5,
            ],
        ];

        foreach ($settings as $setting) {
            SmsNotificationSetting::query()->updateOrCreate(
                [
                    'notification_type' => $setting['notification_type'],
                    'timing_type' => $setting['timing_type'],
                    'days_offset' => $setting['days_offset'],
                ],
                $setting
            );
        }
    }
}