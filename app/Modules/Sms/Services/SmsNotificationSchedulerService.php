<?php

namespace App\Modules\Sms\Services;

use App\Models\AnnualPeriod;
use App\Models\SmsNotificationSetting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use InvalidArgumentException;

class SmsNotificationSchedulerService
{
    /**
     * Application timezone.
     */
    private const TIMEZONE = 'Africa/Addis_Ababa';

    /**
     * Notification timing types.
     */
    private const TIMING_BEFORE = 'BEFORE';

    private const TIMING_AFTER = 'AFTER';

    /**
     * Supported notification types.
     */
    private const TYPE_PAYMENT_REMINDER = 'PAYMENT_REMINDER';

    private const TYPE_PENALTY_NOTICE = 'PENALTY_NOTICE';

    /**
     * Get all notification schedules due on the reference date.
     *
     * Each returned notification contains:
     * - annual_period
     * - setting
     * - notification_type
     * - scheduled_date
     *
     * @return SupportCollection<int, array>
     */
    public function getDueNotifications(
        ?Carbon $referenceDate = null
    ): SupportCollection {
        $referenceDate = $this->normalizeDate($referenceDate);

        $notifications = collect();

        $settings = SmsNotificationSetting::query()
            ->where('is_enabled', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($settings->isEmpty()) {
            return $notifications;
        }

        $periods = AnnualPeriod::query()
            ->whereIn('status', [
                'ACTIVE',
                'CLOSED',
            ])
            ->whereNotNull('end_date')
            ->orderBy('end_date')
            ->get();

        foreach ($periods as $period) {
            foreach ($settings as $setting) {
                if (!$this->isSupportedSetting($setting)) {
                    continue;
                }

                if (!$this->isApplicableToPeriod($setting, $period)) {
                    continue;
                }

                $scheduledDate = $this->calculateScheduledDate(
                    $period,
                    $setting
                );

                if (!$scheduledDate->isSameDay($referenceDate)) {
                    continue;
                }

                $notifications->push([
                    'annual_period' => $period,

                    'setting' => $setting,

                    'notification_type' => $setting->notification_type,

                    'scheduled_date' => $scheduledDate->toDateString(),
                ]);
            }
        }

        return $notifications;
    }

    /**
     * Get due payment reminder notifications.
     *
     * Only ACTIVE annual periods are eligible.
     *
     * @return SupportCollection<int, array>
     */
    public function getDuePaymentReminders(
        ?Carbon $referenceDate = null
    ): SupportCollection {
        return $this->getDueNotifications($referenceDate)
            ->filter(
                fn (array $notification): bool =>
                    $notification['notification_type']
                    === self::TYPE_PAYMENT_REMINDER
            )
            ->values();
    }

    /**
     * Get due penalty notification schedules.
     *
     * This only identifies due schedules.
     * It does not establish penalty eligibility.
     *
     * An authoritative penalty assessment source must be connected
     * before penalty campaigns can be generated or sent.
     *
     * @return SupportCollection<int, array>
     */
    public function getDuePenaltyNotifications(
        ?Carbon $referenceDate = null
    ): SupportCollection {
        return $this->getDueNotifications($referenceDate)
            ->filter(
                fn (array $notification): bool =>
                    $notification['notification_type']
                    === self::TYPE_PENALTY_NOTICE
            )
            ->values();
    }

    /**
     * Calculate the scheduled notification date.
     *
     * BEFORE:
     *     end_date - days_offset
     *
     * AFTER:
     *     end_date + days_offset
     */
    public function calculateScheduledDate(
        AnnualPeriod $period,
        SmsNotificationSetting $setting
    ): Carbon {
        if (!$period->end_date) {
            throw new InvalidArgumentException(
                'Annual period payment deadline is missing.'
            );
        }

        $timingType = strtoupper((string) $setting->timing_type);

        $daysOffset = (int) $setting->days_offset;

        if ($daysOffset < 0) {
            throw new InvalidArgumentException(
                'Notification days offset cannot be negative.'
            );
        }

        $deadline = Carbon::parse(
            $period->end_date,
            self::TIMEZONE
        )->startOfDay();

        return match ($timingType) {
            self::TIMING_BEFORE => $deadline->copy()
                ->subDays($daysOffset),

            self::TIMING_AFTER => $deadline->copy()
                ->addDays($daysOffset),

            default => throw new InvalidArgumentException(
                "Unsupported notification timing type: {$timingType}"
            ),
        };
    }

    /**
     * Normalize the reference date to the application timezone.
     */
    private function normalizeDate(?Carbon $referenceDate): Carbon
    {
        return $referenceDate
            ? $referenceDate->copy()->setTimezone(self::TIMEZONE)->startOfDay()
            : Carbon::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * Determine whether a notification setting is supported.
     */
    private function isSupportedSetting(
        SmsNotificationSetting $setting
    ): bool {
        $type = strtoupper((string) $setting->notification_type);

        $timing = strtoupper((string) $setting->timing_type);

        if ($type === self::TYPE_PAYMENT_REMINDER) {
            return $timing === self::TIMING_BEFORE;
        }

        if ($type === self::TYPE_PENALTY_NOTICE) {
            return $timing === self::TIMING_AFTER;
        }

        return false;
    }

    /**
     * Determine whether a notification setting applies to a period.
     */
    private function isApplicableToPeriod(
        SmsNotificationSetting $setting,
        AnnualPeriod $period
    ): bool {
        $type = strtoupper((string) $setting->notification_type);

        if ($type === self::TYPE_PAYMENT_REMINDER) {
            return $period->status === 'ACTIVE';
        }

        if ($type === self::TYPE_PENALTY_NOTICE) {
            return in_array(
                $period->status,
                ['ACTIVE', 'CLOSED'],
                true
            );
        }

        return false;
    }
}
