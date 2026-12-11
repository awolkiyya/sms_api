<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class SmsService
{
    private string $baseUrl;

    private string $token;

    private string $senderId;

    private string $paymentUrl;

    /**
     * HTTP timeout in seconds.
     */
    private int $timeout = 30;

    /**
     * Connection timeout in seconds.
     */
    private int $connectTimeout = 10;

    public function __construct()
    {
        $this->baseUrl = rtrim(
            (string) config('services.dagu_sms.base_url', ''),
            '/'
        );

        $this->token = (string) config(
            'services.dagu_sms.token',
            ''
        );

        $this->senderId = (string) config(
            'services.dagu_sms.sender_id',
            '9141'
        );

        $this->paymentUrl = rtrim(
            (string) config('app.payment_url', ''),
            '/'
        );

        if ($this->baseUrl === '' || $this->token === '') {
            Log::critical('Dagu SMS configuration is missing.', [
                'base_url_configured' => $this->baseUrl !== '',
                'token_configured' => $this->token !== '',
                'sender_id_configured' => $this->senderId !== '',
            ]);

            throw new RuntimeException(
                'Dagu SMS configuration is missing.'
            );
        }

        if ($this->senderId === '') {
            throw new RuntimeException(
                'Dagu SMS sender ID is missing.'
            );
        }

        Log::debug('Dagu SMS service initialized.', [
            'base_url' => $this->baseUrl,
            'sender_id' => $this->senderId,
            'timeout_seconds' => $this->timeout,
            'connect_timeout_seconds' => $this->connectTimeout,
        ]);
    }

    /**
     * Send SMS to a single phone number.
     *
     * A successful response means the gateway accepted the request.
     * It does not confirm delivery to the recipient's handset.
     */
    public function sendByPhone(
        string $phone,
        string $message,
        bool $flash = false
    ): array {
        return $this->sendSms(
            $phone,
            $message,
            $flash,
            $this->requestId()
        );
    }

    /**
     * Send revenue payment link SMS.
     */
    public function sendPaymentLink(
        string $phone,
        string $taxpayerName,
        string $paymentToken,
        bool $flash = false
    ): array {
        if ($this->paymentUrl === '') {
            return $this->failure(
                'Payment URL is not configured.',
                $this->requestId()
            );
        }

        if ($paymentToken === '') {
            return $this->failure(
                'Payment token is required.',
                $this->requestId()
            );
        }

        $paymentLink = $this->paymentUrl
            . '/p/'
            . rawurlencode($paymentToken);

        $message = "Dear {$taxpayerName}, "
            . "your revenue payment is pending. "
            . "Pay securely here: {$paymentLink}";

        return $this->sendSms(
            $phone,
            $message,
            $flash,
            $this->requestId()
        );
    }

    /**
     * Send OTP SMS.
     *
     * The OTP itself is never logged.
     */
    public function sendOtp(string $phone): array
    {
        $requestId = $this->requestId();

        $otp = (string) random_int(100000, 999999);

        $message = "Your verification code is {$otp}.";

        $response = $this->sendSms(
            $phone,
            $message,
            false,
            $requestId
        );

        return [
            'otp' => $otp,
            'response' => $response,
        ];
    }

    /**
     * Send bulk SMS.
     *
     * Intended for controlled bulk operations.
     * Campaign delivery should use individual queued recipient jobs
     * for recipient-level tracking and retry control.
     */
    public function sendBulk(
        array $phones,
        string $message,
        bool $flash = false
    ): array {
        $requestId = $this->requestId();

        $startedAt = microtime(true);

        if (trim($message) === '') {
            return $this->failure(
                'SMS message cannot be empty.',
                $requestId
            );
        }

        if (empty($phones)) {
            return $this->failure(
                'At least one recipient is required.',
                $requestId
            );
        }

        try {
            $normalizedPhones = [];

            $invalidCount = 0;

            foreach ($phones as $phone) {
                try {
                    $normalizedPhones[] = $this->normalizePhone(
                        (string) $phone
                    );
                } catch (InvalidArgumentException $e) {
                    $invalidCount++;

                    Log::warning('Invalid phone number skipped in bulk SMS.', [
                        'request_id' => $requestId,
                        'phone' => $this->maskPhone((string) $phone),
                    ]);
                }
            }

            $normalizedPhones = array_values(
                array_unique($normalizedPhones)
            );

            if (empty($normalizedPhones)) {
                return $this->failure(
                    'No valid recipient phone numbers were provided.',
                    $requestId,
                    [
                        'invalid_recipients' => $invalidCount,
                        'duration_ms' => $this->durationMs($startedAt),
                    ]
                );
            }

            Log::info('Bulk SMS request started.', [
                'request_id' => $requestId,
                'recipient_count' => count($normalizedPhones),
                'invalid_recipient_count' => $invalidCount,
                'message_length' => mb_strlen($message),
            ]);

            $response = $this->performRequest(
                url: $this->baseUrl . '/to-phone-list',
                payload: [
                    'senderID' => $this->senderId,
                    'message' => $message,
                    'phones' => $normalizedPhones,
                    'flash' => $flash,
                ],
                requestId: $requestId,
                operation: 'bulk_sms'
            );

            $result = $this->formatResponse(
                $response,
                $requestId,
                $startedAt
            );

            $result['recipient_count'] = count($normalizedPhones);
            $result['invalid_recipient_count'] = $invalidCount;

            return $result;

        } catch (Throwable $e) {
            return $this->handleException(
                $e,
                $requestId,
                $startedAt,
                'bulk_sms'
            );
        }
    }

    /**
     * Internal single-recipient SMS sender.
     */
    private function sendSms(
        string $phone,
        string $message,
        bool $flash,
        string $requestId
    ): array {
        $startedAt = microtime(true);

        if (trim($message) === '') {
            return $this->failure(
                'SMS message cannot be empty.',
                $requestId
            );
        }

        try {
            $normalizedPhone = $this->normalizePhone($phone);

            Log::info('SMS request started.', [
                'request_id' => $requestId,
                'phone' => $this->maskPhone($normalizedPhone),
                'message_length' => mb_strlen($message),
                'flash' => $flash,
            ]);

            $response = $this->performRequest(
                url: $this->baseUrl . '/by-phone',
                payload: [
                    'senderID' => $this->senderId,
                    'message' => $message,
                    'phone' => $normalizedPhone,
                    'flash' => $flash,
                ],
                requestId: $requestId,
                operation: 'single_sms'
            );

            $result = $this->formatResponse(
                $response,
                $requestId,
                $startedAt
            );

            Log::log(
                $response->successful() ? 'info' : 'warning',
                'SMS gateway request completed.',
                [
                    'request_id' => $requestId,
                    'phone' => $this->maskPhone($normalizedPhone),
                    'status' => $result['status'],
                    'http_status' => $result['http_status'],
                    'ambiguous' => $result['ambiguous'],
                    'duration_ms' => $result['duration_ms'],
                ]
            );

            return $result;

        } catch (Throwable $e) {
            return $this->handleException(
                $e,
                $requestId,
                $startedAt,
                'single_sms',
                $phone
            );
        }
    }

    /**
     * Execute a single HTTP request.
     *
     * Deliberately does not retry POST requests automatically.
     * The caller's queued job must control retry eligibility.
     */
    private function performRequest(
        string $url,
        array $payload,
        string $requestId,
        string $operation
    ): Response {
        Log::debug('Dispatching Dagu SMS request.', [
            'request_id' => $requestId,
            'operation' => $operation,
            'url' => $url,
            'payload_keys' => array_keys($payload),
        ]);

        return Http::timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->withToken($this->token)
            ->acceptJson()
            ->post($url, $payload);
    }

    /**
     * Format the gateway response.
     *
     * HTTP 408 and 5xx responses are treated as ambiguous because
     * the gateway may have accepted the SMS before returning an error.
     *
     * These outcomes must not be automatically retried.
     */
    private function formatResponse(
        Response $response,
        string $requestId,
        float $startedAt
    ): array {
        $successful = $response->successful();

        $httpStatus = $response->status();

        /*
         * Conservative retry protection:
         *
         * 408 = request timeout
         * 5xx = gateway/server error
         *
         * The gateway may have processed the SMS before returning
         * either response.
         */
        $ambiguous = $httpStatus === 408 || $httpStatus >= 500;

        $json = null;

        try {
            $json = $response->json();
        } catch (Throwable) {
            // The gateway may return a non-JSON response.
        }

        $providerMessageId = null;

        if (is_array($json)) {
            $providerMessageId = $json['message_id']
                ?? $json['messageId']
                ?? $json['id']
                ?? null;
        }

        $result = [
            'status' => $successful ? 'success' : 'failed',

            // Success means accepted by the gateway, not handset delivery.
            'accepted' => $successful,

            'ambiguous' => $ambiguous,

            'http_status' => $httpStatus,

            'provider_message_id' => $providerMessageId,

            'provider_response' => $json,

            'request_id' => $requestId,

            'duration_ms' => $this->durationMs($startedAt),
        ];

        if (!$successful) {
            $result['error'] = $ambiguous
                ? 'The gateway returned a timeout or server error. SMS acceptance could not be confirmed.'
                : 'SMS gateway returned an unsuccessful response.';
        }

        Log::debug('Dagu SMS response received.', [
            'request_id' => $requestId,
            'http_status' => $httpStatus,
            'accepted' => $successful,
            'ambiguous' => $ambiguous,
            'duration_ms' => $result['duration_ms'],
            'provider_message_id' => $providerMessageId,
        ]);

        return $result;
    }

    /**
     * Normalize and validate Ethiopian mobile numbers.
     *
     * Accepted examples:
     *
     * 0912345678
     * 0712345678
     * 912345678
     * 712345678
     * 251912345678
     * +251912345678
     *
     * Returns:
     * +251912345678
     */
    private function normalizePhone(string $phone): string
    {
        $phone = trim($phone);

        $phone = preg_replace(
            '/[\s\-\(\)]/',
            '',
            $phone
        );

        if (!is_string($phone) || $phone === '') {
            throw new InvalidArgumentException(
                'Phone number is required.'
            );
        }

        if (str_starts_with($phone, '+251')) {
            $nationalNumber = substr($phone, 4);
        } elseif (str_starts_with($phone, '251')) {
            $nationalNumber = substr($phone, 3);
        } elseif (str_starts_with($phone, '0')) {
            $nationalNumber = substr($phone, 1);
        } else {
            $nationalNumber = $phone;
        }

        /*
         * Ethiopian mobile numbers:
         * 9XXXXXXXX or 7XXXXXXXX
         */
        if (!preg_match('/^[79][0-9]{8}$/', $nationalNumber)) {
            throw new InvalidArgumentException(
                'Invalid Ethiopian mobile phone number.'
            );
        }

        return '+251' . $nationalNumber;
    }

    /**
     * Mask phone number for logs.
     */
    private function maskPhone(string $phone): string
    {
        $phone = preg_replace('/\s+/', '', $phone);

        if (strlen($phone) <= 5) {
            return '*****';
        }

        return substr($phone, 0, 5)
            . str_repeat('*', max(0, strlen($phone) - 7))
            . substr($phone, -2);
    }

    /**
     * Handle request exceptions.
     *
     * A connection exception can be ambiguous: the gateway may
     * have accepted the SMS before the connection failed.
     */
    private function handleException(
        Throwable $exception,
        string $requestId,
        float $startedAt,
        string $operation,
        ?string $phone = null
    ): array {
        $ambiguous = $exception instanceof ConnectionException;

        Log::error('Dagu SMS request exception.', [
            'request_id' => $requestId,
            'operation' => $operation,
            'phone' => $phone
                ? $this->maskPhone($phone)
                : null,
            'exception_class' => get_class($exception),
            'error' => $exception->getMessage(),
            'ambiguous_result' => $ambiguous,
            'duration_ms' => $this->durationMs($startedAt),
        ]);

        return [
            'status' => 'failed',

            'accepted' => false,

            'ambiguous' => $ambiguous,

            'error' => $ambiguous
                ? 'The gateway connection failed. SMS acceptance could not be confirmed.'
                : 'SMS request failed.',

            'request_id' => $requestId,

            'duration_ms' => $this->durationMs($startedAt),
        ];
    }

    /**
     * Create a standardized failure result.
     */
    private function failure(
        string $message,
        string $requestId,
        array $additional = []
    ): array {
        return array_merge([
            'status' => 'failed',
            'accepted' => false,
            'ambiguous' => false,
            'error' => $message,
            'request_id' => $requestId,
        ], $additional);
    }

    /**
     * Generate a unique request ID.
     */
    private function requestId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Calculate elapsed milliseconds.
     */
    private function durationMs(float $startedAt): int
    {
        return (int) round(
            (microtime(true) - $startedAt) * 1000
        );
    }
}
