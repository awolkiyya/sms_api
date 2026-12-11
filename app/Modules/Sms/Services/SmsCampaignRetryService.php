<?php

namespace App\Modules\Sms\Services;

use App\Jobs\RetryFailedSmsCampaignRecipientJob;
use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SmsCampaignRetryService
{
    public function __construct(
        protected int $maxAttempts = 3
    ) {
        $this->maxAttempts = max(
            1,
            (int) config('sms.campaigns.max_attempts', 3)
        );
    }

    /**
     * Queue a retry for one failed recipient.
     */
    public function retry(string $recipientId): void
    {
        DB::transaction(function () use ($recipientId) {
            $campaignId = SmsCampaignRecipient::query()
                ->whereKey($recipientId)
                ->value('campaign_id');

            if (!$campaignId) {
                throw new RuntimeException(
                    'SMS campaign recipient was not found.'
                );
            }

            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (!$campaign) {
                throw new RuntimeException(
                    'SMS campaign was not found.'
                );
            }

            $recipient = SmsCampaignRecipient::query()
                ->lockForUpdate()
                ->find($recipientId);

            if (!$recipient) {
                throw new RuntimeException(
                    'SMS campaign recipient was not found.'
                );
            }

            $this->assertCanRetry($campaign, $recipient);

            RetryFailedSmsCampaignRecipientJob::dispatch($recipientId)
                ->afterCommit();
        }, 3);
    }

    /**
     * Queue a coordinator to retry all eligible failed recipients.
     *
     * Returns the number of currently eligible recipients.
     * The coordinator processes them in bounded chunks.
     */
    public function retryCampaign(string $campaignId): int
    {
        return DB::transaction(function () use ($campaignId) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (!$campaign) {
                throw new RuntimeException(
                    'SMS campaign was not found.'
                );
            }

            if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
                throw new RuntimeException(
                    'Cancelled campaigns cannot be retried.'
                );
            }

            $eligibleQuery = SmsCampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->where(
                    'delivery_status',
                    SmsCampaignRecipient::STATUS_FAILED
                )
                ->where('attempts', '<', $this->maxAttempts);

            // Ambiguous outcomes must never be automatically retried.
            $eligibleQuery->where(function ($query) {
                $query->whereNull('provider_response')
                    ->orWhereRaw(
                        "COALESCE(provider_response->'_delivery'->>'ambiguous', 'false') <> 'true'"
                    );
            });

            $eligibleCount = (clone $eligibleQuery)->count();

            if ($eligibleCount === 0) {
                return 0;
            }

            RetryFailedSmsCampaignRecipientJob::dispatchForCampaign(
                $campaign->id
            )->afterCommit();

            return $eligibleCount;
        }, 3);
    }

    /**
     * Check whether a failed recipient can be retried.
     */
    public function canRetry(
        SmsCampaignRecipient $recipient
    ): bool {
        $recipient->loadMissing('campaign');

        if (!$recipient->campaign) {
            return false;
        }

        try {
            $this->assertCanRetry(
                $recipient->campaign,
                $recipient
            );

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Enforce retry eligibility.
     */
    private function assertCanRetry(
        SmsCampaign $campaign,
        SmsCampaignRecipient $recipient
    ): void {
        if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
            throw new RuntimeException(
                'Cancelled campaigns cannot be retried.'
            );
        }

        if (
            $recipient->delivery_status
            !== SmsCampaignRecipient::STATUS_FAILED
        ) {
            throw new RuntimeException(
                'Only failed SMS recipients can be retried.'
            );
        }

        if ($recipient->attempts >= $this->maxAttempts) {
            throw new RuntimeException(
                'The maximum number of SMS attempts has been reached.'
            );
        }

        if ($this->hasAmbiguousOutcome($recipient)) {
            throw new RuntimeException(
                'This SMS has an ambiguous delivery outcome and cannot be retried automatically.'
            );
        }
    }

    /**
     * Detect whether the gateway may already have accepted the SMS.
     */
    private function hasAmbiguousOutcome(
        SmsCampaignRecipient $recipient
    ): bool {
        $providerResponse = $recipient->provider_response;

        if (is_string($providerResponse)) {
            $providerResponse = json_decode(
                $providerResponse,
                true
            );
        }

        return is_array($providerResponse)
            && filter_var(
                data_get(
                    $providerResponse,
                    '_delivery.ambiguous',
                    false
                ),
                FILTER_VALIDATE_BOOLEAN
            );
    }
}
