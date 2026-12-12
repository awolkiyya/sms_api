<?php

namespace App\Jobs;

use App\Contracts\SmsGatewayInterface;
use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use App\Modules\Sms\Services\SmsCampaignRecipientMessageService;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class RetryFailedSmsCampaignRecipientJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 120;

    public int $tries = 1;

    private const CAMPAIGN_CHUNK_SIZE = 1000;

    public function __construct(
        public ?string $recipientId = null,
        public ?string $campaignId = null,
        public ?string $lastRecipientId = null,
    ) {
        $this->onQueue('sms-campaigns');
    }

    /**
     * Dispatch a campaign-wide retry coordinator.
     */
    public static function dispatchForCampaign(string $campaignId): mixed
    {
        return static::dispatch(
            null,
            $campaignId,
            null
        )->onQueue('sms-campaigns');
    }

    public function handle(
        SmsGatewayInterface $smsGateway,
        SmsCampaignRecipientMessageService $messageService
    ): void {
        if ($this->batch()?->cancelled()) {
            return;
        }

        if ($this->campaignId !== null) {
            $this->processCampaignRetries();

            return;
        }

        if ($this->recipientId === null) {
            throw new RuntimeException(
                'A recipient ID or campaign ID is required.'
            );
        }

        $this->retryOneRecipient(
            $smsGateway,
            $messageService
        );
    }

    /**
     * Process one bounded campaign retry chunk.
     */
    private function processCampaignRetries(): void
    {
        $campaign = SmsCampaign::query()
            ->find($this->campaignId);

        if (!$campaign) {
            return;
        }

        if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
            return;
        }

        $maxAttempts = max(
            1,
            (int) config('sms.campaigns.max_attempts', 3)
        );

        $query = SmsCampaignRecipient::query()
            ->where('campaign_id', $this->campaignId)
            ->where(
                'delivery_status',
                SmsCampaignRecipient::STATUS_FAILED
            )
            ->where('attempts', '<', $maxAttempts)
            ->where(function ($query) {
                $query->whereNull('provider_response')
                    ->orWhereRaw(
                        "COALESCE(provider_response->'_delivery'->>'ambiguous', 'false') <> 'true'"
                    );
            });

        if ($this->lastRecipientId !== null) {
            $query->where('id', '>', $this->lastRecipientId);
        }

        $recipientIds = $query
            ->orderBy('id')
            ->limit(self::CAMPAIGN_CHUNK_SIZE)
            ->pluck('id');

        if ($recipientIds->isEmpty()) {
            $this->finalizeCampaignRetry();

            return;
        }

        $jobs = [];

        foreach ($recipientIds as $recipientId) {
            $jobs[] = new self(
                (string) $recipientId
            );
        }

        $campaignId = $this->campaignId;
        $lastRecipientId = (string) $recipientIds->last();

        Bus::batch($jobs)
            ->name("SMS Campaign Retry {$campaignId}")
            ->allowFailures()
            ->finally(function (Batch $batch) use (
                $campaignId,
                $lastRecipientId
            ) {
                self::dispatch(
                    null,
                    $campaignId,
                    $lastRecipientId
                )->onQueue('sms-campaigns');
            })
            ->onQueue('sms-campaigns')
            ->dispatch();
    }

    /**
     * Retry one recipient.
     */
    private function retryOneRecipient(
        SmsGatewayInterface $smsGateway,
        SmsCampaignRecipientMessageService $messageService
    ): void {
        $recipient = $this->claimRecipient();

        if (!$recipient) {
            return;
        }

        $sendAttempted = false;

        try {
            $message = $messageService->build($recipient);

            $sendAttempted = true;

            $response = $smsGateway->send(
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

            Log::error('SMS recipient retry failed.', [
                'campaign_id' => $recipient->campaign_id,
                'recipient_id' => $recipient->id,
                'send_attempted' => $sendAttempted,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Atomically claim an eligible failed recipient.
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
                || $campaign->status === SmsCampaign::STATUS_CANCELLED
            ) {
                return null;
            }

            $recipient = SmsCampaignRecipient::query()
                ->lockForUpdate()
                ->find($this->recipientId);

            if (!$recipient) {
                return null;
            }

            $maxAttempts = max(
                1,
                (int) config('sms.campaigns.max_attempts', 3)
            );

            if (
                $recipient->delivery_status
                    !== SmsCampaignRecipient::STATUS_FAILED
                || $recipient->attempts >= $maxAttempts
                || $this->hasAmbiguousOutcome($recipient)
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

            // Reopen the campaign while retry processing is in progress.
            if ($campaign->status !== SmsCampaign::STATUS_PROCESSING) {
                $campaign->status = SmsCampaign::STATUS_PROCESSING;
                $campaign->completed_at = null;
                $campaign->failed_at = null;
                $campaign->save();
            }

            return $recipient;
        }, 3);
    }

    /**
     * Mark recipient as successfully sent.
     */
    private function markSent(array $response): void
    {
        $this->updateClaimedRecipient(
            function (SmsCampaignRecipient $recipient) use ($response) {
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
            }
        );
    }

    /**
     * Mark recipient as rejected by the gateway.
     */
    private function markRejected(array $response): void
    {
        $this->updateClaimedRecipient(
            function (SmsCampaignRecipient $recipient) use ($response) {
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
            }
        );
    }

    /**
     * Mark recipient as failed.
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
                $recipient->delivery_status =
                    SmsCampaignRecipient::STATUS_FAILED;

                $recipient->provider_message_id =
                    $response['provider_message_id'] ?? null;

                $recipient->provider_response =
                    $this->deliveryMetadata($response, $ambiguous);

                $recipient->error_message =
                    $response['error'] ?? 'SMS retry failed.';

                $recipient->failed_at = now();
                $recipient->sent_at = null;

                $recipient->save();
            }
        );
    }

    /**
     * Only update recipients that are still QUEUED.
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
                || $recipient->delivery_status
                    !== SmsCampaignRecipient::STATUS_QUEUED
            ) {
                return;
            }

            $callback($recipient);
        }, 3);
    }

    /**
     * Finalize campaign retry after all selected chunks finish.
     */
    private function finalizeCampaignRetry(): void
    {
        DB::transaction(function () {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (
                !$campaign
                || $campaign->status === SmsCampaign::STATUS_CANCELLED
            ) {
                return;
            }

            $statistics = SmsCampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->selectRaw('COUNT(*) AS total_recipients')
                ->selectRaw(
                    "COUNT(*) FILTER (WHERE delivery_status = ?) AS total_queued",
                    [SmsCampaignRecipient::STATUS_QUEUED]
                )
                ->selectRaw(
                    "COUNT(*) FILTER (WHERE delivery_status = ?) AS total_sent",
                    [SmsCampaignRecipient::STATUS_SENT]
                )
                ->selectRaw(
                    "COUNT(*) FILTER (WHERE delivery_status = ?) AS total_failed",
                    [SmsCampaignRecipient::STATUS_FAILED]
                )
                ->first();

            $campaign->total_recipients =
                (int) $statistics->total_recipients;

            $campaign->total_queued =
                (int) $statistics->total_queued;

            $campaign->total_sent =
                (int) $statistics->total_sent;

            $campaign->total_failed =
                (int) $statistics->total_failed;

            if ($campaign->total_queued > 0) {
                // Remaining QUEUED recipients require investigation/recovery.
                $campaign->status = SmsCampaign::STATUS_FAILED;
                $campaign->failed_at = now();
                $campaign->completed_at = null;
            } else {
                // Retry processing has finished. Some recipients may remain
                // FAILED or REJECTED after reaching their retry limit.
                $campaign->status = SmsCampaign::STATUS_COMPLETED;
                $campaign->completed_at = now();
                $campaign->failed_at = null;
            }

            $campaign->save();
        });
    }

    /**
     * Check whether a previous gateway outcome was ambiguous.
     *
     * Ambiguous recipients must not be retried automatically because
     * the provider may already have accepted the SMS.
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

    /**
     * Attach internal delivery metadata to the provider response.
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
     * Handle unexpected permanent queue failure after claiming a recipient.
     *
     * Conservatively mark the outcome ambiguous to prevent duplicate SMS.
     */
    public function failed(?Throwable $exception): void
    {
        if ($this->recipientId === null) {
            return;
        }

        $this->markFailed(
            [
                'error' => $exception?->getMessage()
                    ?? 'SMS retry queue job failed unexpectedly.',
                'provider_response' => null,
            ],
            true
        );

        Log::error('SMS recipient retry queue job permanently failed.', [
            'recipient_id' => $this->recipientId,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
