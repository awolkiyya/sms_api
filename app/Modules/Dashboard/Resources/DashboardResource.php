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
        return [
            'annual_periods' => $this->resource['annual_periods'] ?? [],

            'selected_period' => $this->resource['selected_period'] ?? null,

            'statistics' => [
                'total_traders' => (int) (
                    $this->resource['statistics']['total_traders'] ?? 0
                ),

                'annual_traders' => (int) (
                    $this->resource['statistics']['annual_traders'] ?? 0
                ),

                'paid_traders' => (int) (
                    $this->resource['statistics']['paid_traders'] ?? 0
                ),

                'unpaid_traders' => (int) (
                    $this->resource['statistics']['unpaid_traders'] ?? 0
                ),

                'sms_submitted' => (int) (
                    $this->resource['statistics']['sms_submitted'] ?? 0
                ),
            ],
        ];
    }
}
