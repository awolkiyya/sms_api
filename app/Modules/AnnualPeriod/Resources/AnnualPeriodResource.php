<?php

namespace App\Modules\AnnualPeriod\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AnnualPeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'name' => $this->name,

            // Ethiopian calendar year label, e.g. 2019 for 2019/2020.
            'year' => (int) $this->year,

            // Dates are stored as Gregorian dates in the database.
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),

            'status' => $this->status,

            'description' => $this->description,

            'statistics' => [
                'total_traders' => $this->whenCounted('annualTraders'),
                'active_traders' => $this->whenCounted('activeAnnualTraders'),
                'paid_traders' => $this->whenCounted('paidAnnualTraders'),
                'unpaid_traders' => $this->whenCounted('unpaidAnnualTraders'),
            ],

            'created_at' => $this->created_at?->toISOString(),

            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}