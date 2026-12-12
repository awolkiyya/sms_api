<?php

namespace App\Modules\Sms\Gateways;

use App\Contracts\SmsGatewayInterface;
use App\Services\SmsService;

class DaguSmsGateway implements SmsGatewayInterface
{
    public function __construct(
        private readonly SmsService $smsService
    ) {}

    public function send(
        string $phoneNumber,
        string $message
    ): array {
        return $this->smsService->sendByPhone(
            $phoneNumber,
            $message
        );
    }
}
