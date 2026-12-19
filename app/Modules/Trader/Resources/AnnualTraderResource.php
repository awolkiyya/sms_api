<?php

namespace App\Modules\Trader\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AnnualTraderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'annual_period_id' => $this->annual_period_id,

            'trader' => $this->whenLoaded(
                'trader',
                fn () => [
                    'id' => $this->trader?->id,
                    'tin' => $this->trader?->tin,
                    'owner_name' => $this->trader?->owner_name,
                    'phone_number' => $this->trader?->phone_number,
                ]
            ),

            'tin' => $this->whenLoaded(
                'trader',
                fn () => $this->trader?->tin
            ),

            'owner_name' => $this->whenLoaded(
                'trader',
                fn () => $this->trader?->owner_name
            ),

            'phone_number' => $this->whenLoaded(
                'trader',
                fn () => $this->trader?->phone_number
            ),

            'license_count' => isset($this->licenses_count)
                ? (int) $this->licenses_count
                : null,

            /*
            |--------------------------------------------------------------------------
            | Renewal Counts
            |--------------------------------------------------------------------------
            |
            | PAID   = RENEWED
            | UNPAID = NOT_RENEWED
            |
            */

            'renewed_license_count' => isset($this->renewed_licenses_count)
                ? (int) $this->renewed_licenses_count
                : null,

            'not_renewed_license_count' => isset($this->not_renewed_licenses_count)
                ? (int) $this->not_renewed_licenses_count
                : null,

            /*
            |--------------------------------------------------------------------------
            | License Details
            |--------------------------------------------------------------------------
            */

            'licenses' => $this->whenLoaded(
                'licenses',
                fn () => $this->licenses->map(
                    fn ($license) => [
                        'id' => $license->id,

                        'trader_license_id' => $license->trader_license_id,

                        'license_number' => $license->traderLicense?->license_number,

                        'business_name' => $license->traderLicense?->business_name,

                        'city' => $license->traderLicense?->city,

                        'subcity' => $license->traderLicense?->subcity,

                        'wereda' => $license->traderLicense?->wereda,

                        'payment_status' => $license->payment_status,

                        // Derived from payment_status.
                        'renewal_status' => $license->renewal_status,
                    ]
                )
            ),

            /*
            |--------------------------------------------------------------------------
            | Annual Period
            |--------------------------------------------------------------------------
            */

            'annual_period' => $this->whenLoaded(
                'annualPeriod',
                fn () => $this->annualPeriod ? [
                    'id' => $this->annualPeriod->id,
                    'name' => $this->annualPeriod->name,
                    'year' => $this->annualPeriod->year,
                    'status' => $this->annualPeriod->status,
                    'start_date' => $this->annualPeriod->start_date,
                    'end_date' => $this->annualPeriod->end_date,
                ] : null
            ),

            'created_at' => $this->created_at,

            'updated_at' => $this->updated_at,
        ];
    }
}
