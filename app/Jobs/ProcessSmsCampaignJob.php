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

    public function handle(): void
    {
        $campaign = DB::transaction(function () {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (!$campaign) {
                return null;
            }

            if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
                return null;
            }

            // Allow recovery if recipient generation previously failed.
            $canResumeFailedGeneration =
                $campaign->status === SmsCampaign::STATUS_FAILED
                && $campaign->recipients_generated_at === null;

            if (
                $campaign->status !== SmsCampaign::STATUS_PROCESSING
                && !$canResumeFailedGeneration
                && !$campaign->canBeProcessed()
            ) {
                return null;
            }

            if ($campaign->status !== SmsCampaign::STATUS_PROCESSING) {
                $campaign->status = SmsCampaign::STATUS_PROCESSING;
                $campaign->started_at ??= now();
                $campaign->completed_at = null;
                $campaign->failed_at = null;
                $campaign->save();
            }

            return $campaign;
        }, 3);

        if (!$campaign) {
            return;
        }

        try {
            // Generate recipients if generation has not completed.
            if ($campaign->recipients_generated_at === null) {
                app(SmsCampaignRecipientCreationService::class)
                    ->create($campaign);

                $campaign->refresh();
            }

            if ($campaign->recipients_generated_at === null) {
                throw new RuntimeException(
                    'Campaign recipient generation did not complete.'
                );
            }

            $this->dispatchNextRecipientBatch();

        } catch (Throwable $exception) {
            $this->failCampaign($exception);

            throw $exception;
        }
    }

    /**
     * Dispatch the next bounded group of pending recipients.
     */
    private function dispatchNextRecipientBatch(): void
    {
        $recipientIds = SmsCampaignRecipient::query()
            ->where('campaign_id', $this->campaignId)
            ->where(
                'delivery_status',
                SmsCampaignRecipient::STATUS_PENDING
            )
            ->orderBy('id')
            ->limit(self::RECIPIENTS_PER_BATCH)
            ->pluck('id');

        if ($recipientIds->isEmpty()) {
            $this->finalizeCampaign();

            return;
        }

        $jobs = [];

        foreach ($recipientIds as $recipientId) {
            $jobs[] = new SendSmsCampaignRecipientJob(
                (string) $recipientId
            );
        }

        $campaignId = $this->campaignId;

        Bus::batch($jobs)
            ->name("SMS Campaign {$campaignId}")
            ->allowFailures()
            ->finally(function (Batch $batch) use ($campaignId) {
                ProcessSmsCampaignJob::dispatch($campaignId)
                    ->onQueue('sms-campaigns');
            })
            ->onQueue('sms-campaigns')
            ->dispatch();
    }

    /**
     * Recalculate campaign statistics after recipient processing finishes.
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

            if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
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
                ->selectRaw(
                    "COUNT(*) FILTER (WHERE delivery_status = ?) AS total_pending",
                    [SmsCampaignRecipient::STATUS_PENDING]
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

            if (
                (int) $statistics->total_pending > 0
                || (int) $statistics->total_queued > 0
            ) {
                // Unprocessed or uncertain recipients remain.
                $campaign->status = SmsCampaign::STATUS_FAILED;
                $campaign->failed_at = now();
                $campaign->completed_at = null;
            } else {
                $campaign->status = SmsCampaign::STATUS_COMPLETED;
                $campaign->completed_at = now();
                $campaign->failed_at = null;
            }

            $campaign->save();
        }, 3);
    }

    /**
     * Mark campaign as failed if recipient generation or dispatch fails.
     */
    private function failCampaign(Throwable $exception): void
    {
        DB::transaction(function () use ($exception) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($this->campaignId);

            if (!$campaign) {
                return;
            }

            if ($campaign->status === SmsCampaign::STATUS_CANCELLED) {
                return;
            }

            $campaign->status = SmsCampaign::STATUS_FAILED;
            $campaign->failed_at = now();
            $campaign->completed_at = null;

            $campaign->save();
        }, 3);

        Log::error('SMS campaign processing failed.', [
            'campaign_id' => $this->campaignId,
            'exception' => $exception->getMessage(),
        ]);
    }
}
