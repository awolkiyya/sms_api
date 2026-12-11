<?php

namespace App\Modules\Sms\Services;

use App\Jobs\ProcessSmsCampaignJob;
use App\Models\AnnualPeriod;
use App\Models\SmsCampaign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GenerateSmsCampaignService
{
    /**
     * Generate a campaign for a due notification.
     *
     * Returns true when a new campaign is created.
     * Returns false when the campaign already exists.
     */
    public function generate(array $notification): bool
    {
        $period = $notification['annual_period'] ?? null;
        $setting = $notification['setting'] ?? null;
        $notificationType = $notification['notification_type'] ?? null;

        if (!$period instanceof AnnualPeriod || !$setting) {
            throw new RuntimeException(
                'Invalid notification schedule data.'
            );
        }

        $campaignType = match ($notificationType) {
            'PAYMENT_REMINDER' => SmsCampaign::TYPE_PAYMENT_REMINDER,
            'PENALTY_NOTICE' => SmsCampaign::TYPE_PENALTY_NOTICE,
            default => throw new RuntimeException(
                'Unsupported SMS notification type.'
            ),
        };

        $scheduledDateValue = $notification['scheduled_date'] ?? null;

        if (!$scheduledDateValue) {
            throw new RuntimeException(
                'Notification scheduled date is missing.'
            );
        }

        $scheduledDate = Carbon::parse($scheduledDateValue)
            ->toDateString();

        $messageKey = match ($campaignType) {
            SmsCampaign::TYPE_PAYMENT_REMINDER => 'payment_reminder',
            SmsCampaign::TYPE_PENALTY_NOTICE => 'penalty_notice',
        };

        $messageBody = config("sms.messages.{$messageKey}");

        if (!is_string($messageBody) || trim($messageBody) === '') {
            throw new RuntimeException(
                ucfirst(str_replace('_', ' ', $messageKey))
                . ' message is missing from SMS configuration.'
            );
        }

        return DB::transaction(function () use (
            $period,
            $setting,
            $scheduledDate,
            $messageBody,
            $campaignType,
            $notificationType,
            $notification
        ): bool {
            /*
             * Lock the annual period to prevent concurrent scheduler
             * executions from creating duplicate campaigns.
             */
            $lockedPeriod = AnnualPeriod::query()
                ->whereKey($period->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedPeriod) {
                throw new RuntimeException(
                    'Annual period not found.'
                );
            }

            /*
             * Check whether this exact notification was already generated.
             */
            $existingCampaign = SmsCampaign::query()
                ->where('annual_period_id', $lockedPeriod->id)
                ->where('campaign_type', $campaignType)
                ->where(
                    'settings->notification_setting_id',
                    (string) $setting->id
                )
                ->where(
                    'settings->scheduled_date',
                    $scheduledDate
                )
                ->exists();

            if ($existingCampaign) {
                return false;
            }

            $campaignTitle = match ($campaignType) {
                SmsCampaign::TYPE_PAYMENT_REMINDER => 'Payment Reminder',
                SmsCampaign::TYPE_PENALTY_NOTICE => 'Penalty Notice',
            };

            $campaign = SmsCampaign::create([
                'annual_period_id' => $lockedPeriod->id,

                'title' => sprintf(
                    '%s - %s - %s',
                    $campaignTitle,
                    $lockedPeriod->name,
                    $scheduledDate
                ),

                'campaign_type' => $campaignType,

                'recipient_filter' => SmsCampaign::FILTER_UNPAID,

                'message_body' => $messageBody,

                'scheduled_at' => now(),

                'status' => SmsCampaign::STATUS_SCHEDULED,

                'settings' => [
                    'notification_setting_id' => (string) $setting->id,
                    'notification_type' => $notificationType,
                    'timing_type' => $notification['timing_type']
                        ?? $setting->timing_type,
                    'days_offset' => $notification['days_offset']
                        ?? $setting->days_offset,
                    'scheduled_date' => $scheduledDate,
                ],

                'created_by' => null,
            ]);

            /*
             * Dispatch only after the campaign transaction commits.
             */
            DB::afterCommit(function () use ($campaign): void {
                ProcessSmsCampaignJob::dispatch($campaign->id)
                    ->onQueue('sms-campaigns');
            });

            return true;
        });
    }
}
