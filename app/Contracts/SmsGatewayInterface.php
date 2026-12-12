<?php

namespace App\Contracts;

interface SmsGatewayInterface
{
    /**
     * Submit an SMS message to the gateway.
     *
     * Expected response:
     *
     * Accepted:
     * [
     *     'accepted' => true,
     *     'rejected' => false,
     *     'provider_message_id' => 'MSG-123',
     *     'provider_response' => [],
     * ]
     *
     * Definitively rejected:
     * [
     *     'accepted' => false,
     *     'rejected' => true,
     *     'error' => 'Invalid phone number',
     *     'provider_response' => [],
     * ]
     *
     * Ambiguous outcome:
     * [
     *     'accepted' => false,
     *     'rejected' => false,
     *     'ambiguous' => true,
     *     'error' => 'Gateway connection timed out',
     *     'provider_response' => [],
     * ]
     *
     * Important:
     * A timeout or connection interruption after submission begins
     * must not be reported as a definitive rejection unless the
     * provider confirms that it did not accept the message.
     */
    public function send(
        string $phoneNumber,
        string $message
    ): array;
}
