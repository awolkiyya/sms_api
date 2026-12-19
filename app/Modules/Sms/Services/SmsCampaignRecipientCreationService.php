<?php

namespace App\Modules\Sms\Services;

use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SmsCampaignRecipientCreationService
{
    private const CHUNK_SIZE = 1000;

    private const GENERATION_LOCK_MINUTES = 30;

    public function __construct(
        protected SmsCampaignRecipientSelectionService $recipientSelectionService
    ) {}

    /**
     * Generate one recipient per trader in bounded chunks.
     *
     * Each recipient stores:
     * - TIN snapshot.
     * - Owner name snapshot.
     * - Phone number snapshot.
     * - Total unpaid licenses count.
     *
     * Returns:
     * - int: Total recipients when generation is complete.
     * - null: Another worker currently owns generation.
     */
    public function create(SmsCampaign $campaign): ?int
    {
        $campaignId = (string) $campaign->id;

        $lock = $this->acquireGenerationLock($campaignId);

        if ($lock['completed']) {
            return $lock['total'];
        }

        if ($lock['busy']) {
            return null;
        }

        $lockToken = $lock['token'];

        try {
            $campaign = SmsCampaign::query()
                ->findOrFail($campaignId);

            $query = $this->recipientSelectionService->select($campaign);

            $query->chunkById(
                self::CHUNK_SIZE,
                function ($annualTraders) use ($campaignId, $lockToken) {
                    // Confirm ownership before processing each chunk.
                    $this->renewGenerationLock(
                        $campaignId,
                        $lockToken
                    );

                    $now = now();
                    $records = [];

                    foreach ($annualTraders as $annualTrader) {
                        $trader = $annualTrader->trader;

                        if (
                            !$trader
                            || blank($trader->phone_number)
                        ) {
                            continue;
                        }

                        $unpaidLicensesCount = (int) (
                            $annualTrader->unpaid_licenses_count ?? 0
                        );

                        // One recipient represents one trader,
                        // regardless of the number of unpaid licenses.
                        if ($unpaidLicensesCount < 1) {
                            continue;
                        }

                        $records[] = [
                            'id' => (string) Str::uuid(),
                            'campaign_id' => $campaignId,

                            // Historical reference only.
                            'annual_trader_id' => $annualTrader->id,

                            // Historical identity snapshots.
                            'tin_snapshot' => $trader->tin,

                            // Business name is no longer a trader-level field.
                            // Keep NULL for newly generated payment reminders.
                            'business_name_snapshot' => null,

                            'owner_name_snapshot' => $trader->owner_name,

                            // Actual SMS destination snapshot.
                            'phone_number_snapshot' => trim(
                                $trader->phone_number
                            ),

                            // Total unpaid licenses for this trader
                            // in the campaign's annual period.
                            'unpaid_licenses_count' => $unpaidLicensesCount,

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

                    // Renew after processing the chunk.
                    $this->renewGenerationLock(
                        $campaignId,
                        $lockToken
                    );
                },
                'id',
                'id'
            );

            return $this->finalizeGeneration(
                $campaignId,
                $lockToken
            );
        } catch (Throwable $exception) {
            try {
                $this->releaseGenerationLock(
                    $campaignId,
                    $lockToken
                );
            } catch (Throwable $releaseException) {
                // Do not hide the original generation exception.
                Log::error(
                    'Failed to release SMS campaign recipient generation lock.',
                    [
                        'campaign_id' => $campaignId,
                        'lock_token' => $lockToken,
                        'release_exception' => $releaseException->getMessage(),
                    ]
                );

                report($releaseException);
            }

            throw $exception;
        }
    }

    /**
     * Acquire the recipient-generation lease.
     */
    private function acquireGenerationLock(string $campaignId): array
    {
        return DB::transaction(function () use ($campaignId) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->findOrFail($campaignId);

            if ($campaign->status !== SmsCampaign::STATUS_PROCESSING) {
                throw new RuntimeException(
                    'Recipients can only be generated for a processing campaign.'
                );
            }

            // Another worker may have completed generation already.
            if ($campaign->recipients_generated_at !== null) {
                return [
                    'completed' => true,
                    'busy' => false,
                    'total' => (int) $campaign->total_recipients,
                ];
            }

            // Do not take over an active generation lease.
            if ($campaign->hasGenerationLock()) {
                return [
                    'completed' => false,
                    'busy' => true,
                    'token' => null,
                ];
            }

            $token = (string) Str::uuid();

            $campaign->generation_lock_token = $token;
            $campaign->generation_lock_expires_at = now()->addMinutes(
                self::GENERATION_LOCK_MINUTES
            );

            $campaign->recipient_generation_started_at ??= now();

            $campaign->save();

            return [
                'completed' => false,
                'busy' => false,
                'token' => $token,
            ];
        }, 3);
    }

    /**
     * Verify lease ownership and renew its expiry.
     */
    private function renewGenerationLock(
        string $campaignId,
        string $lockToken
    ): void {
        DB::transaction(function () use ($campaignId, $lockToken) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->findOrFail($campaignId);

            if ($campaign->status !== SmsCampaign::STATUS_PROCESSING) {
                throw new RuntimeException(
                    'Campaign is no longer processing.'
                );
            }

            if (
                $campaign->generation_lock_token !== $lockToken
                || $campaign->generation_lock_expires_at === null
                || $campaign->generation_lock_expires_at->isPast()
            ) {
                throw new RuntimeException(
                    'Recipient generation lease ownership was lost or expired.'
                );
            }

            $campaign->generation_lock_expires_at = now()->addMinutes(
                self::GENERATION_LOCK_MINUTES
            );

            $campaign->save();
        }, 3);
    }

    /**
     * Finalize generation while this worker still owns the lease.
     */
    private function finalizeGeneration(
        string $campaignId,
        string $lockToken
    ): int {
        return DB::transaction(function () use ($campaignId, $lockToken) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->findOrFail($campaignId);

            if ($campaign->status !== SmsCampaign::STATUS_PROCESSING) {
                throw new RuntimeException(
                    'Campaign is no longer processing. Generation was not finalized.'
                );
            }

            if (
                $campaign->generation_lock_token !== $lockToken
                || $campaign->generation_lock_expires_at === null
                || $campaign->generation_lock_expires_at->isPast()
            ) {
                throw new RuntimeException(
                    'Generation lease ownership was lost before finalization.'
                );
            }

            $totalRecipients = SmsCampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->count();

            $campaign->total_recipients = $totalRecipients;
            $campaign->recipients_generated_at = now();
            $campaign->generation_lock_token = null;
            $campaign->generation_lock_expires_at = null;

            $campaign->save();

            return $totalRecipients;
        }, 3);
    }

    /**
     * Release only the lease owned by this worker.
     */
    private function releaseGenerationLock(
        string $campaignId,
        string $lockToken
    ): void {
        DB::transaction(function () use ($campaignId, $lockToken) {
            $campaign = SmsCampaign::query()
                ->lockForUpdate()
                ->find($campaignId);

            if (
                !$campaign
                || $campaign->generation_lock_token !== $lockToken
            ) {
                return;
            }

            $campaign->generation_lock_token = null;
            $campaign->generation_lock_expires_at = null;

            $campaign->save();
        }, 3);
    }
}
