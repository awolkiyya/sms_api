<?php

namespace App\Modules\Sms\Services;

use App\Models\AnnualTrader;
use App\Models\AnnualTraderLicense;
use App\Models\SmsCampaign;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use RuntimeException;

class SmsCampaignRecipientSelectionService
{
    /**
     * Build the recipient selection query.
     *
     * Returns one AnnualTrader record per trader for the campaign period.
     * Each record includes the total number of unpaid licenses.
     */
    public function select(SmsCampaign $campaign): Builder
    {
        $campaign->loadMissing('annualPeriod');

        if (!$campaign->annualPeriod) {
            throw new RuntimeException(
                'The campaign does not have a valid annual period.'
            );
        }

        return match ($campaign->campaign_type) {
            SmsCampaign::TYPE_PAYMENT_REMINDER =>
                $this->selectUnpaidRecipients($campaign),

            SmsCampaign::TYPE_PENALTY_NOTICE =>
                throw new RuntimeException(
                    'Penalty recipient selection is disabled until an official penalty assessment source is implemented.'
                ),

            default => throw new InvalidArgumentException(
                "Unsupported SMS campaign type: {$campaign->campaign_type}"
            ),
        };
    }

    /**
     * Select one recipient per trader with at least one unpaid license.
     *
     * Example:
     *
     * Trader A:
     *   License 1: UNPAID
     *   License 2: UNPAID
     *   License 3: PAID
     *
     * Result:
     *   One recipient for Trader A.
     *   unpaid_licenses_count = 2
     */
    private function selectUnpaidRecipients(
        SmsCampaign $campaign
    ): Builder {
        if (
            $campaign->recipient_filter !== SmsCampaign::FILTER_UNPAID
        ) {
            throw new InvalidArgumentException(
                'Payment reminder campaigns must target UNPAID traders.'
            );
        }

        return AnnualTrader::query()
            ->select([
                'id',
                'annual_period_id',
                'trader_id',
            ])

            // Count all unpaid licenses belonging to this annual trader.
            ->withCount([
                'licenses as unpaid_licenses_count' => function (
                    Builder $query
                ) {
                    $query->where(
                        'payment_status',
                        AnnualTraderLicense::PAYMENT_UNPAID
                    );
                },
            ])

            // Load the trader information needed for recipient snapshots.
            ->with([
                'trader' => function (Builder $query) {
                    $query->select([
                        'id',
                        'tin',
                        'business_name',
                        'owner_name',
                        'phone_number',
                    ]);
                },
            ])

            // Only the selected annual period.
            ->where(
                'annual_period_id',
                $campaign->annual_period_id
            )

            // Only traders with at least one unpaid license.
            ->whereHas('licenses', function (Builder $query) {
                $query->where(
                    'payment_status',
                    AnnualTraderLicense::PAYMENT_UNPAID
                );
            })

            // A trader must have a usable phone number.
            ->whereHas('trader', function (Builder $query) {
                $query->whereNotNull('phone_number')
                    ->whereRaw("BTRIM(phone_number) <> ''");
            })

            // Stable ordering for chunkById().
            ->orderBy('id');
    }
}
