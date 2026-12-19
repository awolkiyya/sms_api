<?php

namespace App\Modules\Sms\Services;

use App\Models\SmsCampaign;
use App\Models\SmsCampaignRecipient;
use Illuminate\Support\Carbon;
use IntlDateFormatter;
use RuntimeException;
use Throwable;

class SmsCampaignRecipientMessageService
{
    private const TIMEZONE = 'Africa/Addis_Ababa';

    private const ETHIOPIAN_DATE_LOCALE = 'en_US@calendar=ethiopic';

    public function __construct(
        protected SmsMessageBuilder $messageBuilder
    ) {
    }

    /**
     * Build the personalized message for one campaign recipient.
     *
     * Uses saved recipient snapshots and the saved campaign
     * message template so retries use the original information.
     */
    public function build(SmsCampaignRecipient $recipient): string
    {
        $recipient->loadMissing('campaign.annualPeriod');

        $campaign = $recipient->campaign;
        $annualPeriod = $campaign?->annualPeriod;

        if (!$campaign || !$annualPeriod) {
            throw new RuntimeException(
                'Recipient campaign or annual period information is missing.'
            );
        }

        /*
         * Validate supported campaign types.
         */
        if (!in_array(
            $campaign->campaign_type,
            [
                SmsCampaign::TYPE_PAYMENT_REMINDER,
                SmsCampaign::TYPE_PENALTY_NOTICE,
            ],
            true
        )) {
            throw new RuntimeException(
                "Unsupported SMS campaign type: {$campaign->campaign_type}"
            );
        }

        /*
         * Use the saved campaign message template.
         */
        $template = $campaign->message_body;

        if (!is_string($template) || trim($template) === '') {
            throw new RuntimeException(
                'Campaign message template is missing.'
            );
        }

        /*
         * Resolve owner information from the recipient snapshot.
         */
        $ownerName = trim(
            (string) ($recipient->owner_name_snapshot ?? '')
        );

        if ($ownerName === '') {
            throw new RuntimeException(
                "Recipient owner name snapshot is missing for recipient ID: {$recipient->id}."
            );
        }

        /*
         * Resolve annual period information.
         */
        if (
            empty($annualPeriod->year)
            || empty($annualPeriod->end_date)
        ) {
            throw new RuntimeException(
                'Annual period year or payment deadline is missing.'
            );
        }

        /*
         * Convert the Gregorian database deadline
         * into the Ethiopian calendar date for SMS.
         */
        $paymentDeadlineDate = Carbon::parse(
            $annualPeriod->end_date,
            self::TIMEZONE
        )->setTimezone(self::TIMEZONE)->startOfDay();

        $paymentDeadline = $this->formatEthiopianDate(
            $paymentDeadlineDate
        );

        /*
         * Build common placeholders.
         */
        $placeholders = [
            'owner_manager_name' => $ownerName,
            'year' => (string) $annualPeriod->year,
            'payment_deadline' => $paymentDeadline,
        ];

        /*
         * Payment reminder:
         *
         * Read the unpaid license count saved when the
         * recipient was generated.
         *
         * One trader receives one SMS containing the total
         * number of unpaid licenses.
         */
        if (
            $campaign->campaign_type === SmsCampaign::TYPE_PAYMENT_REMINDER
        ) {
            $unrenewedLicenseCount = $recipient->unpaid_licenses_count;

            if (
                $unrenewedLicenseCount === null
                || $unrenewedLicenseCount < 1
            ) {
                throw new RuntimeException(
                    "Valid unpaid license count is missing for recipient ID: {$recipient->id}."
                );
            }

            $remainingDays = $this->calculateRemainingDays(
                $paymentDeadlineDate
            );

            $placeholders['remaining_days'] =
                (string) $remainingDays;

            $placeholders['unrenewed_license_count'] =
                (string) $unrenewedLicenseCount;
        }

        /*
         * Penalty notices remain disabled until an official
         * license-specific penalty assessment is implemented.
         */
        if (
            $campaign->campaign_type === SmsCampaign::TYPE_PENALTY_NOTICE
        ) {
            throw new RuntimeException(
                'Penalty notice message generation is disabled until license-specific penalty assessment is implemented.'
            );
        }

        return $this->messageBuilder->build(
            $campaign->campaign_type,
            $placeholders,
            $template
        );
    }

    /**
     * Calculate remaining calendar days until the deadline.
     *
     * Uses Addis Ababa local dates rather than elapsed hours.
     */
    private function calculateRemainingDays(
        Carbon $paymentDeadline
    ): int {
        $today = Carbon::now(self::TIMEZONE)->startOfDay();

        $deadline = $paymentDeadline
            ->copy()
            ->setTimezone(self::TIMEZONE)
            ->startOfDay();

        if ($today->greaterThanOrEqualTo($deadline)) {
            return 0;
        }

        return (int) $today->diffInDays($deadline);
    }

    /**
     * Format a Gregorian date as an Ethiopian calendar date.
     *
     * Output format: dd/MM/yyyy
     */
    private function formatEthiopianDate(mixed $date): string
    {
        if (!class_exists(IntlDateFormatter::class)) {
            throw new RuntimeException(
                'The PHP intl extension is required for Ethiopian calendar date formatting.'
            );
        }

        try {
            $gregorianDate = Carbon::parse(
                $date,
                self::TIMEZONE
            )->setTimezone(self::TIMEZONE);

            $formatter = new IntlDateFormatter(
                self::ETHIOPIAN_DATE_LOCALE,
                IntlDateFormatter::NONE,
                IntlDateFormatter::NONE,
                self::TIMEZONE,
                IntlDateFormatter::TRADITIONAL,
                'dd/MM/yyyy'
            );

            $formattedDate = $formatter->format(
                $gregorianDate->getTimestamp()
            );

            if (
                $formattedDate === false
                || trim($formattedDate) === ''
            ) {
                throw new RuntimeException(
                    'Unable to convert the payment deadline to the Ethiopian calendar.'
                );
            }

            return $formattedDate;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Failed to format the payment deadline using the Ethiopian calendar.',
                previous: $exception
            );
        }
    }
}
