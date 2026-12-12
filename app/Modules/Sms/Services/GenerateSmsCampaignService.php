<?php

namespace App\Modules\Sms\Services;

use App\Jobs\ProcessSmsCampaignJob;
use App\Models\AnnualPeriod;
use App\Models\SmsCampaign;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GenerateSmsCampaignService
{
    private const TIMEZONE = 'Africa/Addis_Ababa';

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
        $scheduledTime = $notification['scheduled_time'] ?? null;

        if (!$scheduledDateValue || !$scheduledTime) {
            throw new RuntimeException(
                'Notification scheduled date or time is missing.'
            );
        }

        if (!preg_match(
            '/^(?:[01]\d|2[0-3]):[0-5]\d$/',
            $scheduledTime
        )) {
            throw new RuntimeException(
                'Invalid notification scheduled time.'
            );
        }

        $scheduledDate = Carbon::parse(
            $scheduledDateValue,
            self::TIMEZONE
        )->toDateString();

        $scheduledAt = Carbon::createFromFormat(
            'Y-m-d H:i',
            "{$scheduledDate} {$scheduledTime}",
            self::TIMEZONE
        );

        if (
            isset($notification['scheduled_at']) &&
            Carbon::parse(
                $notification['scheduled_at']
            )->setTimezone(self::TIMEZONE)->format('Y-m-d H:i')
                !== $scheduledAt->format('Y-m-d H:i')
        ) {
            throw new RuntimeException(
                'Scheduled date, time, and datetime do not match.'
            );
        }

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
            $scheduledTime,
            $scheduledAt,
            $messageBody,
            $campaignType,
            $notificationType
        ): bool {
            /*
             * Lock the annual period to serialize campaign generation
             * for the same annual period.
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
             * Check whether this exact notification execution
             * has already generated a campaign.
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
                ->where(
                    'settings->scheduled_time',
                    $scheduledTime
                )
                ->exists();

            if ($existingCampaign) {
                return false;
            }

            $campaignTitle = match ($campaignType) {
                SmsCampaign::TYPE_PAYMENT_REMINDER => 'Payment Reminder',
                SmsCampaign::TYPE_PENALTY_NOTICE => 'Penalty Notice',
            };

            $campaign = SmsCampaign::query()->create([
                'annual_period_id' => $lockedPeriod->id,

                'title' => sprintf(
                    '%s - %s - %s %s',
                    $campaignTitle,
                    $lockedPeriod->name,
                    $scheduledDate,
                    $scheduledTime
                ),

                'campaign_type' => $campaignType,

                'recipient_filter' => SmsCampaign::FILTER_UNPAID,

                'message_body' => $messageBody,

                'scheduled_at' => $scheduledAt,

                'status' => SmsCampaign::STATUS_SCHEDULED,

                'settings' => [
                    'notification_setting_id' => (string) $setting->id,
                    'notification_type' => $notificationType,
                    'timing_type' => $setting->timing_type,
                    'days_offset' => $setting->days_offset,
                    'scheduled_date' => $scheduledDate,
                    'scheduled_time' => $scheduledTime,
                    'scheduled_at' => $scheduledAt->toIso8601String(),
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
