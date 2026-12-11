<?php

namespace App\Modules\Sms\Services;

use App\Jobs\ProcessSmsCampaignJob;
use App\Models\SmsCampaign;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SmsCampaignRecoveryService
{
    /**
     * Recover a failed campaign that has no recipient records.
     *
     * Recovery reuses the original campaign and dispatches the
     * normal campaign processing job.
     */
    public function recover(string $campaignId): array
    {
        return DB::transaction(function () use ($campaignId) {
            /*
             * Lock the campaign to prevent concurrent recovery
             * or processing requests.
             */
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (!$campaign) {
                throw new RuntimeException(
                    'SMS campaign was not found.'
                );
            }

            /*
             * Only FAILED campaigns can be recovered.
             */
            if (
                $campaign->status !== SmsCampaign::STATUS_FAILED
            ) {
                throw new RuntimeException(
                    'Only failed SMS campaigns can be recovered.'
                );
            }

            /*
             * Recovery is allowed only when recipient creation
             * did not produce any recipient records.
             *
             * Never recreate recipients when records already exist.
             */
            if ($campaign->recipients()->exists()) {
                throw new RuntimeException(
                    'This campaign cannot be recovered because recipient records already exist.'
                );
            }

            /*
             * Validate the original campaign message snapshot.
             */
            if (
                !is_string($campaign->message_body)
                || trim($campaign->message_body) === ''
            ) {
                throw new RuntimeException(
                    'Campaign message content is missing. The campaign cannot be recovered.'
                );
            }

            /*
             * Reset processing state without changing:
             * - Campaign title
             * - Campaign type
             * - Annual period
             * - Recipient filter
             * - Message snapshot
             * - Original scheduling information
             *
             * The existing processing job will rebuild recipients.
             */
            $campaign->update([
                'status' => SmsCampaign::STATUS_SCHEDULED,
                'started_at' => null,
                'completed_at' => null,
                'failed_at' => null,
                'total_recipients' => 0,
                'total_queued' => 0,
                'total_sent' => 0,
                'total_failed' => 0,
            ]);

            /*
             * Dispatch the normal campaign processing job
             * only after the transaction successfully commits.
             */
            DB::afterCommit(function () use ($campaignId) {
                ProcessSmsCampaignJob::dispatch(
                    $campaignId
                )->onQueue('sms-campaigns');
            });

            return [
                'campaign_id' => $campaign->id,
                'status' => SmsCampaign::STATUS_SCHEDULED,
                'message' => 'Campaign recovery has been accepted and queued for processing.',
            ];
        }, 3);
    }
}
