<?php

namespace App\Jobs;

use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use App\Modules\Sms\Services\SmsCampaignRecipientMessageService;
use App\Services\SmsService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendSmsCampaignRecipientJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 45;

    public int $tries = 1;

    public function __construct(
        public string $recipientId
    ) {
        $this->onQueue('sms-campaigns');
    }

    public function handle(
        SmsService $smsService,
        SmsCampaignRecipientMessageService $messageService
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $recipient = $this->claimRecipient();

        if (!$recipient) {
            return;
        }

        $sendAttempted = false;

        try {
            // Build the personalized multilingual message.
            $message = $messageService->build($recipient);

            // From this point onward, a lost response may mean
            // that the gateway accepted the SMS.
            $sendAttempted = true;

            $response = $smsService->sendByPhone(
                $recipient->phone_number_snapshot,
                $message
            );

            if (!empty($response['accepted'])) {
                $this->markSent($response);

                return;
            }

            if (!empty($response['rejected'])) {
                $this->markRejected($response);

                return;
            }

            $this->markFailed(
                $response,
                (bool) ($response['ambiguous'] ?? false)
            );
        } catch (Throwable $exception) {
            $this->markFailed(
                [
                    'error' => $exception->getMessage(),
                    'provider_response' => null,
                ],
                $sendAttempted
            );

            Log::error('SMS recipient job failed.', [
                'campaign_id' => $recipient->campaign_id,
                'recipient_id' => $recipient->id,
                'send_attempted' => $sendAttempted,
                'exception' => $exception->getMessage(),
            ]);

            // Do not rethrow: this job has already recorded its outcome.
        }
    }

    /**
     * Atomically claim a pending recipient.
     *
     * Lock order is always campaign first, recipient second.
     */
    private function claimRecipient(): ?SmsCampaignRecipient
    {
        return DB::transaction(function () {
            $campaignId = SmsCampaignRecipient::query()
                ->whereKey($this->recipientId)
                ->value('campaign_id');

            if (!$campaignId) {
                return null;
            }

            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (
                !$campaign
                || $campaign->status !== SmsCampaign::STATUS_PROCESSING
            ) {
                return null;
            }

            $recipient = SmsCampaignRecipient::query()
                ->lockForUpdate()
                ->find($this->recipientId);

            if (
                !$recipient
                || $recipient->delivery_status !== SmsCampaignRecipient::STATUS_PENDING
            ) {
                return null;
            }

            $recipient->delivery_status =
                SmsCampaignRecipient::STATUS_QUEUED;

            $recipient->attempts++;

            $recipient->queued_at = now();
            $recipient->last_attempted_at = now();
            $recipient->failed_at = null;
            $recipient->error_message = null;

            $recipient->save();

            return $recipient;
        }, 3);
    }

    /**
     * Mark the recipient as successfully accepted by the SMS gateway.
     */
    private function markSent(array $response): void
    {
        $this->updateClaimedRecipient(function (
            SmsCampaignRecipient $recipient
        ) use ($response) {
            $recipient->delivery_status =
                SmsCampaignRecipient::STATUS_SENT;

            $recipient->provider_message_id =
                $response['provider_message_id'] ?? null;

            $recipient->provider_response =
                $this->deliveryMetadata($response, false);

            $recipient->error_message = null;
            $recipient->sent_at = now();
            $recipient->failed_at = null;

            $recipient->save();
        });
    }

    /**
     * Mark a recipient as rejected by the gateway.
     *
     * Rejected messages are not eligible for automatic retry.
     */
    private function markRejected(array $response): void
    {
        $this->updateClaimedRecipient(function (
            SmsCampaignRecipient $recipient
        ) use ($response) {
            $recipient->delivery_status =
                SmsCampaignRecipient::STATUS_REJECTED;

            $recipient->provider_message_id =
                $response['provider_message_id'] ?? null;

            $recipient->provider_response =
                $this->deliveryMetadata(
                    $response,
                    (bool) ($response['ambiguous'] ?? false)
                );

            $recipient->error_message =
                $response['error'] ?? 'SMS was rejected by the gateway.';

            $recipient->failed_at = now();
            $recipient->sent_at = null;

            $recipient->save();
        });
    }

    /**
     * Mark a recipient as failed.
     *
     * Ambiguous outcomes must not be blindly retried.
     */
    private function markFailed(
        array $response,
        bool $ambiguous
    ): void {
        $this->updateClaimedRecipient(function (
            SmsCampaignRecipient $recipient
        ) use ($response, $ambiguous) {
            $recipient->delivery_status =
                SmsCampaignRecipient::STATUS_FAILED;

            $recipient->provider_message_id =
                $response['provider_message_id'] ?? null;

            $recipient->provider_response =
                $this->deliveryMetadata($response, $ambiguous);

            $recipient->error_message =
                $response['error'] ?? 'SMS sending failed.';

            $recipient->failed_at = now();
            $recipient->sent_at = null;

            $recipient->save();
        });
    }

    /**
     * Update a recipient only while it is still QUEUED.
     */
    private function updateClaimedRecipient(callable $callback): void
    {
        DB::transaction(function () use ($callback) {
            $campaignId = SmsCampaignRecipient::query()
                ->whereKey($this->recipientId)
                ->value('campaign_id');

            if (!$campaignId) {
                return;
            }

            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (!$campaign) {
                return;
            }

            $recipient = SmsCampaignRecipient::query()
                ->lockForUpdate()
                ->find($this->recipientId);

            if (
                !$recipient
                || $recipient->delivery_status !== SmsCampaignRecipient::STATUS_QUEUED
            ) {
                return;
            }

            $callback($recipient);
        }, 3);
    }

    /**
     * Preserve provider response data and attach delivery metadata.
     */
    private function deliveryMetadata(
        array $response,
        bool $ambiguous
    ): array {
        $providerResponse = $response['provider_response'] ?? [];

        if (!is_array($providerResponse)) {
            $providerResponse = [
                'response' => $providerResponse,
            ];
        }

        $providerResponse['_delivery'] = [
            'ambiguous' => $ambiguous,
            'recorded_at' => now()->toIso8601String(),
        ];

        return $providerResponse;
    }

    /**
     * Fallback when Laravel marks this job as failed unexpectedly.
     *
     * A queued recipient is conservatively marked ambiguous because
     * the worker may have stopped after the gateway accepted the SMS.
     */
    public function failed(?Throwable $exception): void
    {
        $this->markFailed(
            [
                'error' => $exception?->getMessage()
                    ?? 'SMS queue job failed unexpectedly.',
                'provider_response' => null,
            ],
            true
        );

        Log::error('SMS recipient queue job permanently failed.', [
            'recipient_id' => $this->recipientId,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
