<?php

namespace App\Modules\Sms\Services;

use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SmsCampaignRecipientCreationService
{
    private const CHUNK_SIZE = 1000;

    public function __construct(
        protected SmsCampaignRecipientSelectionService $recipientSelectionService
    ) {}

    /**
     * Generate campaign recipients in bounded chunks.
     *
     * Returns the total number of recipients belonging to the campaign.
     */
    public function create(SmsCampaign $campaign): int
    {
        $campaign = DB::transaction(function () use ($campaign) {
            $lockedCampaign = SmsCampaign::query()
                ->lockForUpdate()
                ->findOrFail($campaign->id);

            if ($lockedCampaign->status !== SmsCampaign::STATUS_PROCESSING) {
                throw new RuntimeException(
                    'Recipients can only be generated for a processing campaign.'
                );
            }

            // Generation has already completed successfully.
            if ($lockedCampaign->recipients_generated_at !== null) {
                return null;
            }

            // Record the beginning of recipient generation.
            if ($lockedCampaign->recipient_generation_started_at === null) {
                $lockedCampaign->recipient_generation_started_at = now();
                $lockedCampaign->save();
            }

            return $lockedCampaign;
        });

        // Another execution may have already completed generation.
        if ($campaign === null) {
            return SmsCampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->count();
        }

        $query = $this->recipientSelectionService->select($campaign);

        $query->chunkById(
            self::CHUNK_SIZE,
            function ($annualTraders) use ($campaign) {
                $now = now();

                $records = [];

                foreach ($annualTraders as $annualTrader) {
                    $trader = $annualTrader->trader;

                    if (!$trader || blank($trader->phone_number)) {
                        continue;
                    }

                    $records[] = [
                        'id' => (string) Str::uuid(),
                        'campaign_id' => $campaign->id,
                        'annual_trader_id' => $annualTrader->id,
                        'phone_number_snapshot' => trim(
                            $trader->phone_number
                        ),
                        'delivery_status' => SmsCampaignRecipient::STATUS_PENDING,
                        'provider_message_id' => null,
                        'error_message' => null,
                        'provider_response' => null,
                        'queued_at' => null,
                        'last_attempted_at' => null,
                        'sent_at' => null,
                        'failed_at' => null,
                        'attempts' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($records !== []) {
                    DB::table('sms_campaign_recipients')
                        ->insertOrIgnore($records);
                }
            },
            'id',
            'id'
        );

        // Finalize generation only after every eligible chunk has been processed.
        return DB::transaction(function () use ($campaign) {
            $lockedCampaign = SmsCampaign::query()
                ->lockForUpdate()
                ->findOrFail($campaign->id);

            if ($lockedCampaign->status !== SmsCampaign::STATUS_PROCESSING) {
                throw new RuntimeException(
                    'The campaign is no longer processing. Recipient generation was not finalized.'
                );
            }

            if ($lockedCampaign->recipients_generated_at === null) {
                $totalRecipients = SmsCampaignRecipient::query()
                    ->where('campaign_id', $lockedCampaign->id)
                    ->count();

                $lockedCampaign->total_recipients = $totalRecipients;
                $lockedCampaign->recipients_generated_at = now();
                $lockedCampaign->save();
            }

            return (int) $lockedCampaign->total_recipients;
        });
    }
}
