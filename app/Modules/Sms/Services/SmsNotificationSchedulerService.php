<?php

namespace App\Modules\Sms\Services;

use App\Models\AnnualPeriod;
use App\Models\SmsNotificationSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use InvalidArgumentException;

class SmsNotificationSchedulerService
{
    private const TIMEZONE = 'Africa/Addis_Ababa';

    private const TIMING_BEFORE = 'BEFORE';

    private const TIMING_AFTER = 'AFTER';

    private const TYPE_PAYMENT_REMINDER = 'PAYMENT_REMINDER';

    private const TYPE_PENALTY_NOTICE = 'PENALTY_NOTICE';

    /**
     * Get all notification schedules due on the reference date.
     *
     * Each configured daily sending time produces a separate entry.
     *
     * Returned fields:
     * - annual_period
     * - setting
     * - notification_type
     * - scheduled_date
     * - scheduled_time
     * - scheduled_at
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

                $notificationTimes = $this->getNotificationTimes(
                    $setting
                );

                foreach ($notificationTimes as $time) {
                    $scheduledAt = $this->buildScheduledAt(
                        $scheduledDate,
                        $time
                    );

                    // Only return times that are due now or earlier
                    // on the current scheduled date.
                    if ($scheduledAt->greaterThan(Carbon::now(self::TIMEZONE))) {
                        continue;
                    }

                    $notifications->push([
                        'annual_period' => $period,

                        'setting' => $setting,

                        'notification_type' => $setting->notification_type,

                        'scheduled_date' => $scheduledDate->toDateString(),

                        'scheduled_time' => $time,

                        'scheduled_at' => $scheduledAt->toIso8601String(),
                    ]);
                }
            }
        }

        return $notifications
            ->sortBy('scheduled_at')
            ->values();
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

        $timingType = strtoupper(
            (string) $setting->timing_type
        );

        $daysOffset = (int) $setting->days_offset;

        if ($daysOffset < 1) {
            throw new InvalidArgumentException(
                'Notification days offset must be at least 1.'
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
     * Get configured and valid daily notification times.
     *
     * @return array<int, string>
     */
    private function getNotificationTimes(
        SmsNotificationSetting $setting
    ): array {
        $times = $setting->notification_times;

        if (!is_array($times)) {
            return [];
        }

        $validTimes = [];

        foreach ($times as $time) {
            if (!is_string($time)) {
                continue;
            }

            $time = trim($time);

            if (!preg_match(
                '/^(?:[01]\d|2[0-3]):[0-5]\d$/',
                $time
            )) {
                continue;
            }

            $validTimes[] = $time;
        }

        return array_values(
            array_unique($validTimes)
        );
    }

    /**
     * Build the exact scheduled datetime.
     */
    private function buildScheduledAt(
        Carbon $scheduledDate,
        string $time
    ): Carbon {
        return Carbon::createFromFormat(
            'Y-m-d H:i',
            $scheduledDate->toDateString() . ' ' . $time,
            self::TIMEZONE
        );
    }

    /**
     * Normalize the reference date to the application timezone.
     */
    private function normalizeDate(?Carbon $referenceDate): Carbon
    {
        return $referenceDate
            ? $referenceDate->copy()
                ->setTimezone(self::TIMEZONE)
                ->startOfDay()
            : Carbon::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * Determine whether a notification setting is supported.
     */
    private function isSupportedSetting(
        SmsNotificationSetting $setting
    ): bool {
        $type = strtoupper(
            (string) $setting->notification_type
        );

        $timing = strtoupper(
            (string) $setting->timing_type
        );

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
        $type = strtoupper(
            (string) $setting->notification_type
        );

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
