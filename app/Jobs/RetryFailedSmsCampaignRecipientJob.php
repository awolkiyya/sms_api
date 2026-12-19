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

    public int $timeout = 600;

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

    /**
     * Execute either the campaign retry coordinator
     * or a single recipient retry.
     */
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
     *
     * Uses keyset pagination so large campaigns do not load
     * all eligible recipients into memory.
     */
    private function processCampaignRetries(): void
    {
        $campaign = SmsCampaign::query()
            ->find($this->campaignId);

        if (
            !$campaign
            || $campaign->status === SmsCampaign::STATUS_CANCELLED
        ) {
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

            // Required recipient snapshots.
            ->whereNotNull('phone_number_snapshot')
            ->whereRaw("BTRIM(phone_number_snapshot) <> ''")
            ->whereNotNull('owner_name_snapshot')
            ->whereRaw("BTRIM(owner_name_snapshot) <> ''")
            ->whereNotNull('unpaid_licenses_count')
            ->where('unpaid_licenses_count', '>', 0)

            // Exclude ambiguous outcomes.
            ->where(function ($query) {
                $query->whereNull('provider_response')
                    ->orWhereRaw(
                        "COALESCE(provider_response->'_delivery'->>'ambiguous', 'false') <> 'true'"
                    );
            })

            // Exclude non-retryable outcomes.
            ->where(function ($query) {
                $query->whereNull('provider_response')
                    ->orWhereRaw(
                        "COALESCE(provider_response->'_delivery'->>'retryable', 'true') <> 'false'"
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
                recipientId: (string) $recipientId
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
                /*
                 * Continue only after every job in this batch
                 * has finished.
                 */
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
     *
     * Sending uses snapshots only.
     * No trader or annual-trader relationship is loaded.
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
            $phoneNumber = $this->validatedPhoneNumber(
                $recipient->phone_number_snapshot
            );

            /*
             * Build the message from the saved recipient snapshots.
             */
            $message = $messageService->build($recipient);

            /*
             * From this point onward, gateway acceptance is possible.
             */
            $sendAttempted = true;

            $response = $smsGateway->send(
                $phoneNumber,
                $message
            );

            $this->handleGatewayResponse($response);

        } catch (Throwable $exception) {
            /*
             * Before gateway call:
             *   Permanent local failure until corrected.
             *
             * After gateway call:
             *   Ambiguous outcome because the provider may
             *   already have accepted the SMS.
             */
            $this->markFailed(
                [
                    'error' => $exception->getMessage(),
                    'provider_response' => null,
                ],
                ambiguous: $sendAttempted,
                retryable: !$sendAttempted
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
     * Validate the recipient phone snapshot.
     */
    private function validatedPhoneNumber(mixed $phoneNumber): string
    {
        if (!is_string($phoneNumber)) {
            throw new RuntimeException(
                'Recipient phone number snapshot is missing or invalid.'
            );
        }

        $phoneNumber = trim($phoneNumber);

        if ($phoneNumber === '') {
            throw new RuntimeException(
                'Recipient phone number snapshot is empty.'
            );
        }

        return $phoneNumber;
    }

    /**
     * Interpret the SMS gateway response.
     *
     * Accepted:
     *   SENT
     *
     * Definitively rejected:
     *   REJECTED
     *
     * Unknown or invalid:
     *   FAILED + ambiguous
     */
    private function handleGatewayResponse(mixed $response): void
    {
        if (!is_array($response)) {
            $this->markFailed(
                [
                    'error' => 'Invalid SMS gateway response.',
                    'provider_response' => null,
                ],
                ambiguous: true,
                retryable: false
            );

            return;
        }

        $accepted = ($response['accepted'] ?? false) === true;
        $rejected = ($response['rejected'] ?? false) === true;

        /*
         * Contradictory responses cannot be trusted.
         */
        if ($accepted && $rejected) {
            $this->markFailed(
                [
                    'error' => 'SMS gateway returned contradictory acceptance and rejection results.',
                    'provider_response' => $response,
                ],
                ambiguous: true,
                retryable: false
            );

            return;
        }

        if ($accepted) {
            $this->markSent($response);

            return;
        }

        if ($rejected) {
            $this->markRejected($response);

            return;
        }

        /*
         * An unknown response is always ambiguous.
         * Never trust ambiguous=false from an unknown response.
         */
        $this->markFailed(
            $response,
            ambiguous: true,
            retryable: false
        );
    }

    /**
     * Atomically claim an eligible failed recipient.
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
                || !$this->hasRetryableOutcome($recipient)
                || !$this->hasRequiredSnapshots($recipient)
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

            /*
             * Reopen a completed/failed campaign while retrying.
             */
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
     * Verify all required recipient snapshots exist.
     */
    private function hasRequiredSnapshots(
        SmsCampaignRecipient $recipient
    ): bool {
        return is_string($recipient->phone_number_snapshot)
            && trim($recipient->phone_number_snapshot) !== ''
            && is_string($recipient->owner_name_snapshot)
            && trim($recipient->owner_name_snapshot) !== ''
            && $recipient->unpaid_licenses_count !== null
            && (int) $recipient->unpaid_licenses_count > 0;
    }

    /**
     * Determine whether the previous failure is retryable.
     *
     * Malformed metadata is never retryable.
     */
    private function hasRetryableOutcome(
        SmsCampaignRecipient $recipient
    ): bool {
        $providerResponse = $this->normalizeProviderResponse(
            $recipient->provider_response
        );

        if ($providerResponse === null) {
            return $recipient->provider_response === null;
        }

        return filter_var(
            data_get(
                $providerResponse,
                '_delivery.retryable',
                true
            ),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    /**
     * Mark recipient as successfully accepted by the gateway.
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
                    $this->deliveryMetadata($response, false, false);

                $recipient->error_message = null;
                $recipient->sent_at = $timestamp;
                $recipient->failed_at = null;

                $recipient->save();
            }
        );
    }

    /**
     * Mark recipient as definitively rejected by the gateway.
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

                $recipient->provider_response =
                    $this->deliveryMetadata($response, false, false);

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
     * Mark recipient as failed.
     *
     * Ambiguous outcomes must never be automatically retried.
     */
    private function markFailed(
        array $response,
        bool $ambiguous,
        bool $retryable = true
    ): void {
        $this->updateClaimedRecipient(
            function (SmsCampaignRecipient $recipient) use (
                $response,
                $ambiguous,
                $retryable
            ) {
                $timestamp = now();

                $recipient->delivery_status =
                    SmsCampaignRecipient::STATUS_FAILED;

                $recipient->provider_message_id =
                    $this->providerMessageId($response);

                $recipient->provider_response =
                    $this->deliveryMetadata(
                        $response,
                        $ambiguous,
                        $retryable
                    );

                $recipient->error_message =
                    $this->errorMessage(
                        $response,
                        'SMS retry failed.'
                    );

                $recipient->failed_at = $timestamp;
                $recipient->sent_at = null;

                $recipient->save();
            }
        );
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
                    'COUNT(*) FILTER (WHERE delivery_status = ?) AS total_queued',
                    [SmsCampaignRecipient::STATUS_QUEUED]
                )
                ->selectRaw(
                    'COUNT(*) FILTER (WHERE delivery_status = ?) AS total_sent',
                    [SmsCampaignRecipient::STATUS_SENT]
                )
                ->selectRaw(
                    'COUNT(*) FILTER (WHERE delivery_status IN (?, ?)) AS total_failed',
                    [
                        SmsCampaignRecipient::STATUS_FAILED,
                        SmsCampaignRecipient::STATUS_REJECTED,
                    ]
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

            /*
             * Do not mark the campaign completed if recipients
             * are still QUEUED.
             */
            if ($campaign->total_queued > 0) {
                $campaign->status = SmsCampaign::STATUS_FAILED;
                $campaign->failed_at = now();
                $campaign->completed_at = null;
            } else {
                /*
                 * COMPLETED means processing has finished.
                 * Failed/rejected recipient history is preserved.
                 */
                $campaign->status = SmsCampaign::STATUS_COMPLETED;
                $campaign->completed_at = now();
                $campaign->failed_at = null;
            }

            $campaign->save();
        }, 3);
    }

    /**
     * Check whether the previous delivery outcome is ambiguous.
     *
     * Invalid metadata is conservatively treated as ambiguous.
     */
    private function hasAmbiguousOutcome(
        SmsCampaignRecipient $recipient
    ): bool {
        $providerResponse = $this->normalizeProviderResponse(
            $recipient->provider_response
        );

        if ($providerResponse === null) {
            return $recipient->provider_response !== null;
        }

        return filter_var(
            data_get(
                $providerResponse,
                '_delivery.ambiguous',
                false
            ),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    /**
     * Normalize JSON/string provider response data.
     */
    private function normalizeProviderResponse(mixed $response): ?array
    {
        if (is_array($response)) {
            return $response;
        }

        if (!is_string($response) || trim($response) === '') {
            return null;
        }

        $decoded = json_decode($response, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Preserve provider response data and attach internal metadata.
     */
    private function deliveryMetadata(
        array $response,
        bool $ambiguous,
        bool $retryable = true
    ): array {
        $providerResponse = $response['provider_response'] ?? $response;

        if (!is_array($providerResponse)) {
            $providerResponse = [
                'response' => $providerResponse,
            ];
        }

        unset($providerResponse['_delivery']);

        $providerResponse['_delivery'] = [
            'ambiguous' => $ambiguous,
            'retryable' => $retryable,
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
     * Handle unexpected permanent queue failure.
     */
    public function failed(?Throwable $exception): void
    {
        if ($this->recipientId === null) {
            Log::error('SMS campaign retry coordinator permanently failed.', [
                'campaign_id' => $this->campaignId,
                'exception' => $exception?->getMessage(),
            ]);

            /*
             * Do not mark the campaign terminal here.
             * A coordinator failure can occur after a batch has
             * already been dispatched.
             */
            return;
        }

        $this->markFailed(
            [
                'error' => $exception?->getMessage()
                    ?? 'SMS retry queue job failed unexpectedly.',
                'provider_response' => null,
            ],
            ambiguous: true,
            retryable: false
        );

        Log::error('SMS recipient retry queue job permanently failed.', [
            'campaign_id' => $this->campaignId,
            'recipient_id' => $this->recipientId,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
