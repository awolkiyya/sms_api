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

            'owner_name' => $this->owner_name,

            'phone_number' => $this->phone_number,

            'license_count' => $this->whenCounted('licenses'),

            'last_imported_at' => $this->last_imported_at,

            'created_at' => $this->created_at,

            'updated_at' => $this->updated_at,

            /*
            |--------------------------------------------------------------------------
            | Trader Licenses
            |--------------------------------------------------------------------------
            */

            'licenses' => $this->whenLoaded(
                'licenses',
                function () {
                    return $this->licenses->map(
                        function ($license) {
                            return [
                                'id' => $license->id,

                                'license_number' => $license->license_number,

                                'business_name' => $license->business_name,

                                'city' => $license->city,

                                'subcity' => $license->subcity,

                                'wereda' => $license->wereda,

                                'created_at' => $license->created_at,

                                'updated_at' => $license->updated_at,
                            ];
                        }
                    )->values();
                }
            ),

            /*
            |--------------------------------------------------------------------------
            | Annual Registrations
            |--------------------------------------------------------------------------
            */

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

                                'licenses' => $annualTrader->relationLoaded('licenses')
                                    ? $annualTrader->licenses->map(
                                        function ($annualLicense) {
                                            return [
                                                'id' => $annualLicense->id,

                                                'trader_license_id' => $annualLicense->trader_license_id,

                                                'license_number' => $annualLicense->traderLicense?->license_number,

                                                'business_name' => $annualLicense->traderLicense?->business_name,

                                                'payment_status' => $annualLicense->payment_status,
                                            ];
                                        }
                                    )->values()
                                    : null,
                            ];
                        }
                    )->values();
                }
            ),
        ];
    }
}
