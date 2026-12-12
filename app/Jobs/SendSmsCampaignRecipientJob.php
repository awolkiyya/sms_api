<?php

namespace App\Jobs;

use App\Contracts\SmsGatewayInterface;
use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use App\Modules\Sms\Services\SmsCampaignRecipientMessageService;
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

    /**
     * Whether execution reached the gateway call.
     *
     * This flag is only useful during normal exception handling.
     * It is not durable across worker termination.
     */
    private bool $sendAttempted = false;

    public function __construct(
        public string $recipientId
    ) {
        $this->onQueue('sms-campaigns');
    }

    /**
     * Execute the SMS recipient job.
     */
    public function handle(
        SmsGatewayInterface $smsGateway,
        SmsCampaignRecipientMessageService $messageService
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $recipient = $this->claimRecipient();

        if (!$recipient) {
            return;
        }

        try {
            // Build the personalized multilingual message.
            $message = $messageService->build($recipient);

            // From this point onward, the gateway may accept the SMS.
            $this->sendAttempted = true;

            $response = $smsGateway->send(
                $recipient->phone_number_snapshot,
                $message
            );

            // An invalid response means the delivery outcome is unknown.
            if (!is_array($response)) {
                $this->markFailed([
                    'error' => 'Invalid SMS gateway response.',
                    'provider_response' => null,
                ], true);

                return;
            }

            // The gateway contract must return actual boolean values.
            if (($response['accepted'] ?? false) === true) {
                $this->markSent($response);

                return;
            }

            if (($response['rejected'] ?? false) === true) {
                $this->markRejected($response);

                return;
            }

            // An unrecognized response is ambiguous by default.
            $this->markFailed(
                $response,
                (bool) ($response['ambiguous'] ?? true)
            );
        } catch (Throwable $exception) {
            Log::error('SMS recipient job failed.', [
                'campaign_id' => $recipient->campaign_id,
                'recipient_id' => $recipient->id,
                'send_attempted' => $this->sendAttempted,
                'exception' => $exception->getMessage(),
            ]);

            /*
             * If the gateway call was reached, the SMS may already have
             * been accepted even if an exception occurred.
             *
             * If this database update fails, allow the exception to
             * propagate so Laravel does not incorrectly mark the job DONE.
             */
            $this->markFailed([
                'error' => $exception->getMessage(),
                'provider_response' => null,
            ], $this->sendAttempted);
        }
    }

    /**
     * Atomically claim a pending recipient.
     *
     * Lock order:
     * 1. Campaign
     * 2. Recipient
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

            // Defense in depth against premature execution.
            if (
                $campaign->scheduled_at !== null
                && $campaign->scheduled_at->isFuture()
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

            $timestamp = now();

            $recipient->delivery_status =
                SmsCampaignRecipient::STATUS_QUEUED;

            $recipient->attempts++;

            $recipient->queued_at = $timestamp;
            $recipient->last_attempted_at = $timestamp;
            $recipient->failed_at = null;
            $recipient->error_message = null;

            $recipient->save();

            return $recipient;
        }, 3);
    }

    /**
     * Mark the recipient as successfully accepted by the gateway.
     */
    private function markSent(array $response): void
    {
        $this->updateClaimedRecipient(
            function (SmsCampaignRecipient $recipient) use ($response) {
                $timestamp = now();

                $recipient->delivery_status =
                    SmsCampaignRecipient::STATUS_SENT;

                $recipient->provider_message_id =
                    $this->providerMessageId($response);

                $recipient->provider_response =
                    $this->deliveryMetadata($response, false);

                $recipient->error_message = null;
                $recipient->sent_at = $timestamp;
                $recipient->failed_at = null;

                $recipient->save();
            }
        );
    }

    /**
     * Mark a recipient as definitively rejected by the gateway.
     *
     * A definitive rejection is not automatically retried.
     */
    private function markRejected(array $response): void
    {
        $this->updateClaimedRecipient(
            function (SmsCampaignRecipient $recipient) use ($response) {
                $timestamp = now();

                $recipient->delivery_status =
                    SmsCampaignRecipient::STATUS_REJECTED;

                $recipient->provider_message_id =
                    $this->providerMessageId($response);

                // A definitive rejection means the provider did not accept it.
                $recipient->provider_response =
                    $this->deliveryMetadata($response, false);

                $recipient->error_message =
                    $this->errorMessage(
                        $response,
                        'SMS was rejected by the gateway.'
                    );

                $recipient->failed_at = $timestamp;
                $recipient->sent_at = null;

                $recipient->save();
            }
        );
    }

    /**
     * Mark a recipient as failed.
     *
     * Ambiguous outcomes must never be blindly retried.
     */
    private function markFailed(
        array $response,
        bool $ambiguous
    ): void {
        $this->updateClaimedRecipient(
            function (SmsCampaignRecipient $recipient) use (
                $response,
                $ambiguous
            ) {
                $timestamp = now();

                $recipient->delivery_status =
                    SmsCampaignRecipient::STATUS_FAILED;

                $recipient->provider_message_id =
                    $this->providerMessageId($response);

                $recipient->provider_response =
                    $this->deliveryMetadata($response, $ambiguous);

                $recipient->error_message =
                    $this->errorMessage(
                        $response,
                        'SMS sending failed.'
                    );

                $recipient->failed_at = $timestamp;
                $recipient->sent_at = null;

                $recipient->save();
            }
        );
    }

    /**
     * Update a recipient only while it is still QUEUED.
     *
     * This prevents a late failure callback from overwriting an already
     * recorded SENT, FAILED, or REJECTED result.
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
     * Extract a valid provider message ID.
     */
    private function providerMessageId(array $response): ?string
    {
        $messageId = $response['provider_message_id'] ?? null;

        if (!is_string($messageId) && !is_numeric($messageId)) {
            return null;
        }

        $messageId = trim((string) $messageId);

        return $messageId !== '' ? $messageId : null;
    }

    /**
     * Extract a safe error message.
     */
    private function errorMessage(
        array $response,
        string $default
    ): string {
        $error = $response['error'] ?? null;

        if (!is_string($error) && !is_numeric($error)) {
            return $default;
        }

        $error = trim((string) $error);

        return $error !== '' ? $error : $default;
    }

    /**
     * Fallback when Laravel permanently fails this job.
     *
     * A worker may terminate after the gateway accepts the SMS but before
     * the result is persisted. Therefore, this outcome is always ambiguous.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('SMS recipient queue job permanently failed.', [
            'recipient_id' => $this->recipientId,
            'send_attempted' => $this->sendAttempted,
            'outcome' => 'AMBIGUOUS',
            'exception' => $exception?->getMessage(),
        ]);

        $this->markFailed([
            'error' => $exception?->getMessage()
                ?? 'SMS queue job failed unexpectedly.',
            'provider_response' => null,
        ], true);
    }
}
