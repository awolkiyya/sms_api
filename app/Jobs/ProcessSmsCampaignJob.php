<?php

namespace App\Jobs;

use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use App\Modules\Sms\Services\SmsCampaignRecipientCreationService;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ProcessSmsCampaignJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 120;

    public int $tries = 1;

    private const RECIPIENTS_PER_BATCH = 1000;

    public function __construct(
        public string $campaignId
    ) {
        $this->onQueue('sms-campaigns');
    }

    /**
     * Process a campaign and dispatch its next recipient batch.
     */
    public function handle(): void
    {
        $campaign = $this->prepareCampaign();

        if (!$campaign) {
            return;
        }

        try {
            /*
            |--------------------------------------------------------------------------
            | Generate Recipients
            |--------------------------------------------------------------------------
            */

            if (!$campaign->isRecipientGenerationComplete()) {
                $campaign->refresh();

                if ($campaign->hasGenerationLock()) {
                    Log::info(
                        'SMS campaign recipient generation is already in progress.',
                        [
                            'campaign_id' => $this->campaignId,
                            'generation_lock_expires_at' =>
                                $campaign->generation_lock_expires_at,
                        ]
                    );

                    return;
                }

                $totalRecipients = app(
                    SmsCampaignRecipientCreationService::class
                )->create($campaign);

                // Another worker owns the generation lease.
                if ($totalRecipients === null) {
                    Log::info(
                        'SMS campaign recipient generation was skipped because another worker owns the generation lock.',
                        [
                            'campaign_id' => $this->campaignId,
                        ]
                    );

                    return;
                }

                $campaign->refresh();

                if (!$campaign->isRecipientGenerationComplete()) {
                    throw new RuntimeException(
                        'Recipient generation returned successfully but was not finalized.'
                    );
                }

                Log::info(
                    'SMS campaign recipient generation completed.',
                    [
                        'campaign_id' => $this->campaignId,
                        'total_recipients' => $totalRecipients,
                    ]
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Dispatch Next Recipient Batch
            |--------------------------------------------------------------------------
            */

            $this->dispatchNextRecipientBatch();

        } catch (Throwable $exception) {
            $campaign = SmsCampaign::query()
                ->find($this->campaignId);

            if (!$campaign) {
                Log::warning(
                    'SMS campaign could not be found after a processing error.',
                    [
                        'campaign_id' => $this->campaignId,
                        'exception' => $exception->getMessage(),
                    ]
                );

                throw $exception;
            }

            /*
             * Another worker may own recipient generation.
             */
            if (
                !$campaign->isRecipientGenerationComplete()
                && $campaign->hasGenerationLock()
            ) {
                Log::info(
                    'SMS campaign generation is owned by another worker.',
                    [
                        'campaign_id' => $this->campaignId,
                        'generation_lock_expires_at' =>
                            $campaign->generation_lock_expires_at,
                        'exception' => $exception->getMessage(),
                    ]
                );

                return;
            }

            /*
             * Never fail a campaign while a batch reservation exists.
             *
             * The batch may already have been persisted by Laravel.
             */
            if ($campaign->hasActiveBatch()) {
                Log::warning(
                    'SMS campaign has an unresolved batch reservation.',
                    [
                        'campaign_id' => $this->campaignId,
                        'active_batch_id' => $campaign->active_batch_id,
                        'active_batch_token' => $campaign->active_batch_token,
                        'exception' => $exception->getMessage(),
                    ]
                );

                return;
            }

            $this->failCampaign($exception);

            throw $exception;
        }
    }

    /**
     * Validate and prepare the campaign for processing.
     */
    private function prepareCampaign(): ?SmsCampaign
    {
        return DB::transaction(function () {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (!$campaign) {
                return null;
            }

            // Terminal campaigns must never restart automatically.
            if (in_array(
                $campaign->status,
                [
                    SmsCampaign::STATUS_CANCELLED,
                    SmsCampaign::STATUS_COMPLETED,
                    SmsCampaign::STATUS_FAILED,
                ],
                true
            )) {
                return null;
            }

            // Never process before the scheduled time.
            if (
                $campaign->scheduled_at !== null
                && $campaign->scheduled_at->isFuture()
            ) {
                return null;
            }

            // An active batch must be reconciled first.
            if ($campaign->hasActiveBatch()) {
                Log::info(
                    'SMS campaign processing skipped because a batch is active.',
                    [
                        'campaign_id' => $campaign->id,
                        'active_batch_id' => $campaign->active_batch_id,
                        'active_batch_token' => $campaign->active_batch_token,
                    ]
                );

                return null;
            }

            // Accept PROCESSING, DRAFT, and SCHEDULED only.
            if (
                $campaign->status !== SmsCampaign::STATUS_PROCESSING
                && !$campaign->canBeProcessed()
            ) {
                return null;
            }

            if (!$campaign->isProcessing()) {
                $campaign->status = SmsCampaign::STATUS_PROCESSING;
                $campaign->started_at ??= now();
                $campaign->completed_at = null;
                $campaign->failed_at = null;

                $campaign->save();
            }

            return $campaign;
        }, 3);
    }

    /**
     * Atomically reserve and dispatch the next recipient batch.
     */
    private function dispatchNextRecipientBatch(): void
    {
        $reservation = DB::transaction(function () {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (
                !$campaign
                || $campaign->status !== SmsCampaign::STATUS_PROCESSING
                || $campaign->hasActiveBatch()
                || !$campaign->isRecipientGenerationComplete()
            ) {
                return null;
            }

            // Defense in depth for scheduled campaigns.
            if (
                $campaign->scheduled_at !== null
                && $campaign->scheduled_at->isFuture()
            ) {
                return null;
            }

            /*
             * Only PENDING recipients can be dispatched.
             *
             * QUEUED recipients are never automatically resent because
             * their previous gateway delivery outcome may be ambiguous.
             */
            $recipientIds = SmsCampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->where(
                    'delivery_status',
                    SmsCampaignRecipient::STATUS_PENDING
                )
                ->orderBy('id')
                ->limit(self::RECIPIENTS_PER_BATCH)
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();

            if ($recipientIds === []) {
                return [
                    'empty' => true,
                    'token' => null,
                    'recipient_ids' => [],
                ];
            }

            $token = (string) Str::uuid();

            /*
             * Laravel generates the batch ID during dispatch.
             * We initially reserve the campaign using our own token.
             */
            $campaign->active_batch_token = $token;
            $campaign->active_batch_id = null;
            $campaign->batch_dispatching_at = now();

            $campaign->save();

            return [
                'empty' => false,
                'token' => $token,
                'recipient_ids' => $recipientIds,
            ];
        }, 3);

        if ($reservation === null) {
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | No Pending Recipients
        |--------------------------------------------------------------------------
        */

        if ($reservation['empty']) {
            $this->finalizeCampaign();

            return;
        }

        $token = $reservation['token'];

        try {
            $jobs = [];

            foreach ($reservation['recipient_ids'] as $recipientId) {
                $jobs[] = new SendSmsCampaignRecipientJob(
                    $recipientId
                );
            }

            $campaignId = $this->campaignId;

            /*
             * Include the reservation token in the batch name.
             *
             * This allows recovery to identify a persisted batch even
             * if the worker crashes before saving the generated batch ID.
             */
            $batch = Bus::batch($jobs)
                ->name(
                    "SMS Campaign {$campaignId} Reservation {$token}"
                )
                ->allowFailures()
                ->finally(function (Batch $batch) use (
                    $campaignId,
                    $token
                ) {
                    try {
                        /*
                         * Release only this batch's reservation.
                         *
                         * The batch ID may be null if the batch finished
                         * before the dispatching worker saved it.
                         */
                        self::releaseBatchReservation(
                            $campaignId,
                            $token,
                            $batch->id
                        );

                        /*
                         * Dispatch the next processing job.
                         */
                        self::dispatch($campaignId)
                            ->onQueue('sms-campaigns');

                        Log::info(
                            'SMS campaign batch completed. Next processing job dispatched.',
                            [
                                'campaign_id' => $campaignId,
                                'batch_id' => $batch->id,
                                'processed_jobs' => $batch->processedJobs(),
                                'failed_jobs' => $batch->failedJobs,
                            ]
                        );
                    } catch (Throwable $exception) {
                        Log::error(
                            'SMS campaign batch completion callback failed.',
                            [
                                'campaign_id' => $campaignId,
                                'batch_id' => $batch->id,
                                'batch_token' => $token,
                                'exception' => $exception->getMessage(),
                            ]
                        );

                        /*
                         * Scheduled recovery must inspect the batch
                         * and campaign reservation before retrying.
                         */
                    }
                })
                ->onQueue('sms-campaigns')
                ->dispatch();

            /*
             * Save Laravel's generated batch ID.
             *
             * If the batch has already finished and its callback released
             * the reservation, this operation safely does nothing.
             */
            self::attachBatchId(
                $campaignId,
                $token,
                $batch->id
            );

            Log::info(
                'SMS campaign recipient batch dispatched.',
                [
                    'campaign_id' => $campaignId,
                    'batch_id' => $batch->id,
                    'batch_token' => $token,
                    'recipient_count' => count(
                        $reservation['recipient_ids']
                    ),
                ]
            );

        } catch (Throwable $exception) {
            /*
             * Do not release the reservation here.
             *
             * Laravel may already have persisted the batch.
             * Recovery must inspect the reservation token and batch name.
             */
            Log::error(
                'SMS campaign batch dispatch failed.',
                [
                    'campaign_id' => $this->campaignId,
                    'batch_token' => $token,
                    'exception' => $exception->getMessage(),
                ]
            );

            throw $exception;
        }
    }

    /**
     * Attach Laravel's generated batch ID to the reservation.
     */
    private static function attachBatchId(
        string $campaignId,
        string $token,
        string $batchId
    ): void {
        DB::transaction(function () use (
            $campaignId,
            $token,
            $batchId
        ) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (!$campaign) {
                return;
            }

            // The callback may already have released this reservation.
            if ($campaign->active_batch_token !== $token) {
                return;
            }

            // Do not overwrite a different batch ID.
            if (
                $campaign->active_batch_id !== null
                && $campaign->active_batch_id !== $batchId
            ) {
                Log::warning(
                    'SMS campaign batch ID could not be attached because another batch ID is already stored.',
                    [
                        'campaign_id' => $campaignId,
                        'expected_batch_id' => $batchId,
                        'current_batch_id' => $campaign->active_batch_id,
                    ]
                );

                return;
            }

            $campaign->active_batch_id = $batchId;

            $campaign->save();
        }, 3);
    }

    /**
     * Release the reservation only when the token matches.
     */
    private static function releaseBatchReservation(
        string $campaignId,
        string $token,
        string $batchId
    ): void {
        DB::transaction(function () use (
            $campaignId,
            $token,
            $batchId
        ) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (!$campaign) {
                return;
            }

            if ($campaign->active_batch_token !== $token) {
                Log::warning(
                    'SMS campaign batch reservation was not released because token ownership did not match.',
                    [
                        'campaign_id' => $campaignId,
                        'expected_batch_token' => $token,
                        'current_batch_token' => $campaign->active_batch_token,
                    ]
                );

                return;
            }

            /*
             * If an ID is already attached, it must match the
             * completing batch. A null ID is allowed because the
             * callback can execute before attachBatchId().
             */
            if (
                $campaign->active_batch_id !== null
                && $campaign->active_batch_id !== $batchId
            ) {
                Log::warning(
                    'SMS campaign batch reservation was not released because the batch ID did not match.',
                    [
                        'campaign_id' => $campaignId,
                        'expected_batch_id' => $batchId,
                        'current_batch_id' => $campaign->active_batch_id,
                    ]
                );

                return;
            }

            $campaign->active_batch_token = null;
            $campaign->active_batch_id = null;
            $campaign->batch_dispatching_at = null;

            $campaign->save();
        }, 3);
    }

    /**
     * Recalculate campaign statistics after all batches are processed.
     */
    private function finalizeCampaign(): void
    {
        DB::transaction(function () {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (!$campaign) {
                return;
            }

            if (
                $campaign->status !== SmsCampaign::STATUS_PROCESSING
                || $campaign->hasActiveBatch()
                || !$campaign->isRecipientGenerationComplete()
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
                ->selectRaw(
                    'COUNT(*) FILTER (WHERE delivery_status = ?) AS total_pending',
                    [SmsCampaignRecipient::STATUS_PENDING]
                )
                ->first();

            $totalPending = (int) $statistics->total_pending;
            $totalQueued = (int) $statistics->total_queued;

            $campaign->total_recipients =
                (int) $statistics->total_recipients;

            $campaign->total_queued = $totalQueued;

            $campaign->total_sent =
                (int) $statistics->total_sent;

            $campaign->total_failed =
                (int) $statistics->total_failed;

            /*
             * PENDING recipients were not dispatched.
             * QUEUED recipients have unresolved delivery outcomes.
             *
             * Neither condition should be reported as successful completion.
             */
            if ($totalPending > 0 || $totalQueued > 0) {
                $campaign->status = SmsCampaign::STATUS_FAILED;
                $campaign->failed_at = now();
                $campaign->completed_at = null;
            } else {
                /*
                 * COMPLETED means processing has finished.
                 * Individual delivery failures remain visible in statistics.
                 */
                $campaign->status = SmsCampaign::STATUS_COMPLETED;
                $campaign->completed_at = now();
                $campaign->failed_at = null;
            }

            $campaign->save();

            Log::info(
                'SMS campaign finalization completed.',
                [
                    'campaign_id' => $campaign->id,
                    'status' => $campaign->status,
                    'total_recipients' => $campaign->total_recipients,
                    'total_queued' => $campaign->total_queued,
                    'total_sent' => $campaign->total_sent,
                    'total_failed' => $campaign->total_failed,
                    'total_pending' => $totalPending,
                ]
            );
        }, 3);
    }

    /**
     * Mark a campaign as failed after an unrecoverable processing error.
     */
    private function failCampaign(Throwable $exception): void
    {
        DB::transaction(function () {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (!$campaign) {
                return;
            }

            if (in_array(
                $campaign->status,
                [
                    SmsCampaign::STATUS_CANCELLED,
                    SmsCampaign::STATUS_COMPLETED,
                    SmsCampaign::STATUS_FAILED,
                ],
                true
            )) {
                return;
            }

            // Do not fail a campaign while a batch is reserved.
            if ($campaign->hasActiveBatch()) {
                return;
            }

            $campaign->status = SmsCampaign::STATUS_FAILED;
            $campaign->failed_at = now();
            $campaign->completed_at = null;

            $campaign->save();
        }, 3);

        Log::error(
            'SMS campaign processing failed.',
            [
                'campaign_id' => $this->campaignId,
                'exception' => $exception->getMessage(),
            ]
        );
    }

    /**
     * Log permanent queue-level failures, including worker timeouts.
     *
     * Campaign recovery is handled by scheduled reconciliation.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error(
            'SMS campaign processing job permanently failed.',
            [
                'campaign_id' => $this->campaignId,
                'exception' => $exception?->getMessage(),
            ]
        );
    }
}
