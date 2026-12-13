<?php

namespace App\Modules\Trader\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TraderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'tin' => $this->tin,

            'business_name' => $this->business_name,

            // Trader owner or manager information
            'owner_name' => $this->owner_name,

            'phone_number' => $this->phone_number,

            // Trader location information
            'city' => $this->city,

            'subcity' => $this->subcity,

            'wereda' => $this->wereda,

            'last_imported_at' => $this->last_imported_at,

            'created_at' => $this->created_at,

            'updated_at' => $this->updated_at,

            'annual_traders_count' => $this->whenCounted(
                'annualTraders'
            ),

            'annual_traders' => $this->whenLoaded(
                'annualTraders',
                function () {
                    return $this->annualTraders->map(
                        function ($annualTrader) {
                            return [
                                'id' => $annualTrader->id,

                                'annual_period_id' => $annualTrader->annual_period_id,

                                'annual_period' => $annualTrader->annualPeriod
                                    ? [
                                        'id' => $annualTrader->annualPeriod->id,
                                        'name' => $annualTrader->annualPeriod->name,
                                        'year' => $annualTrader->annualPeriod->year,
                                        'status' => $annualTrader->annualPeriod->status,
                                        'start_date' => $annualTrader->annualPeriod->start_date,
                                        'end_date' => $annualTrader->annualPeriod->end_date,
                                    ]
                                    : null,

                                'registration_status' => $annualTrader->registration_status,

                                'payment_status' => $annualTrader->payment_status,

                                'joined_at' => $annualTrader->joined_at,

                                'removed_at' => $annualTrader->removed_at,
                            ];
                        }
                    )->values();
                }
            ),
        ];
    }
}
