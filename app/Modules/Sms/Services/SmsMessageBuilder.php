<?php

namespace App\Modules\Sms\Services;

use InvalidArgumentException;
use RuntimeException;

class SmsMessageBuilder
{
    /**
     * Map campaign types to SMS configuration keys.
     */
    private const MESSAGE_KEYS = [
        'PAYMENT_REMINDER' => 'payment_reminder',
        'PENALTY_NOTICE' => 'penalty_notice',
    ];

    /**
     * Required placeholders for each campaign type.
     */
    private const REQUIRED_FIELDS = [
        'PAYMENT_REMINDER' => [
            'owner_manager_name',
            'year',
            'payment_deadline',
            'remaining_days',
            'unrenewed_license_count',
        ],

        'PENALTY_NOTICE' => [
            'owner_manager_name',
            'business_name',
            'year',
            'payment_deadline',
        ],
    ];

    /**
     * Build a personalized SMS message.
     *
     * When a campaign template snapshot is supplied, use it instead
     * of loading the latest template from configuration.
     */
    public function build(
        string $campaignType,
        array $data,
        ?string $templateOverride = null
    ): string {
        $campaignType = strtoupper(trim($campaignType));

        if (!isset(self::MESSAGE_KEYS[$campaignType])) {
            throw new InvalidArgumentException(
                "Unsupported SMS campaign type: {$campaignType}"
            );
        }

        $messageKey = self::MESSAGE_KEYS[$campaignType];

        $template = $templateOverride
            ?? config("sms.messages.{$messageKey}");

        if (!is_string($template) || trim($template) === '') {
            throw new RuntimeException(
                "SMS message template is missing for {$campaignType}."
            );
        }

        $requiredFields = self::REQUIRED_FIELDS[$campaignType];

        // Ensure every required placeholder exists in the template.
        foreach ($requiredFields as $field) {
            $placeholder = '{' . $field . '}';

            if (!str_contains($template, $placeholder)) {
                throw new RuntimeException(
                    "SMS template for {$campaignType} is missing required placeholder: {$placeholder}"
                );
            }
        }

        // Validate and prepare placeholder values.
        $placeholders = [];

        foreach ($requiredFields as $field) {
            if (
                !array_key_exists($field, $data)
                || !is_scalar($data[$field])
                || trim((string) $data[$field]) === ''
            ) {
                throw new InvalidArgumentException(
                    "Missing or invalid SMS placeholder: {$field}"
                );
            }

            $value = trim((string) $data[$field]);

            // License count must be a non-negative integer.
            if ($field === 'unrenewed_license_count') {
                if (
                    !ctype_digit($value)
                    || (int) $value < 0
                ) {
                    throw new InvalidArgumentException(
                        'The unrenewed license count must be a non-negative integer.'
                    );
                }

                $value = (string) (int) $value;
            }

            $placeholders['{' . $field . '}'] = $value;
        }

        // Replace placeholders.
        $message = strtr($template, $placeholders);

        // Detect unresolved placeholders.
        if (preg_match('/\{[a-zA-Z0-9_]+\}/', $message, $matches)) {
            throw new RuntimeException(
                'Unresolved SMS placeholder: ' . $matches[0]
            );
        }

        $message = trim($message);

        if ($message === '') {
            throw new RuntimeException(
                'Generated SMS message cannot be empty.'
            );
        }

        return $message;
    }
}
