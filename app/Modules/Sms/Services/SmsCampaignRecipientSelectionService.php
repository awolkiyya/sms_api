<?php

namespace App\Modules\Sms\Services;

use App\Models\AnnualTrader;
use App\Models\SmsCampaign;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use RuntimeException;

class SmsCampaignRecipientSelectionService
{
    /**
     * Build the eligible annual trader query.
     *
     * The query is not executed here. The caller processes
     * the results in bounded chunks using chunkById().
     */
    public function select(SmsCampaign $campaign): Builder
    {
        $campaign->loadMissing('annualPeriod');

        if (!$campaign->annualPeriod) {
            throw new RuntimeException(
                'The campaign does not have a valid annual period.'
            );
        }

        if (
            (string) $campaign->annualPeriod->id
            !== (string) $campaign->annual_period_id
        ) {
            throw new RuntimeException(
                'The campaign annual period relationship is inconsistent.'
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
     * Build the query for unpaid annual traders.
     *
     * Eligibility:
     * - Belongs to the campaign's annual period.
     * - Has UNPAID payment status.
     * - Has an associated trader.
     * - Has a non-empty phone number.
     *
     * Registration status is intentionally ignored.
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
            ->with([
                'trader' => function ($query) {
                    $query->select([
                        'id',
                        'phone_number',
                    ]);
                },
            ])
            ->where(
                'annual_period_id',
                $campaign->annual_period_id
            )
            ->where(
                'payment_status',
                AnnualTrader::PAYMENT_UNPAID
            )
            ->whereHas('trader', function ($query) {
                $query->whereNotNull('phone_number')
                    ->whereRaw("TRIM(phone_number) <> ''");
            })
            ->orderBy('id');
    }
}
