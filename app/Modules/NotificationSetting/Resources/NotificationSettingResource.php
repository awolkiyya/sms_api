<?php

namespace App\Modules\NotificationSetting\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'name' => $this->name,

            'notification_type' => $this->notification_type,

            'timing_type' => $this->timing_type,

            'days_offset' => $this->days_offset,

            'notification_times' => $this->notification_times ?? [],

            'is_enabled' => (bool) $this->is_enabled,

            'sort_order' => $this->sort_order,

            'created_at' => $this->created_at,

            'updated_at' => $this->updated_at,
        ];
    }
}
