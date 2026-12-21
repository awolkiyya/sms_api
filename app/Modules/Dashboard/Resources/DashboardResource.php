<?php

namespace App\Modules\Dashboard\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DashboardResource extends JsonResource
{
    /**
     * Transform the dashboard data into an API response.
     */
    public function toArray(Request $request): array
    {
        $statistics = $this->resource['statistics'] ?? [];

        return [
            'annual_periods' => $this->resource['annual_periods'] ?? [],

            'selected_period' => $this->resource['selected_period'] ?? null,

            'statistics' => [
                'total_traders' => (int) (
                    $statistics['total_traders'] ?? 0
                ),

                'total_licenses' => (int) (
                    $statistics['total_licenses'] ?? 0
                ),

                'annual_traders' => (int) (
                    $statistics['annual_traders'] ?? 0
                ),

                'annual_renewed' => (int) (
                    $statistics['annual_renewed'] ?? 0
                ),

                'annual_not_renewed' => (int) (
                    $statistics['annual_not_renewed'] ?? 0
                ),

                'sms_submitted' => (int) (
                    $statistics['sms_submitted'] ?? 0
                ),
            ],
        ];
    }
}
