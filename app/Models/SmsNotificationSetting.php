<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsNotificationSetting extends Model
{
    protected $table = 'sms_notification_settings';

    protected $fillable = [
        'name',
        'notification_type',
        'timing_type',
        'days_offset',
        'is_enabled',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'days_offset' => 'integer',
            'is_enabled' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
