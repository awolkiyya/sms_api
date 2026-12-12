<?php

namespace App\Modules\Sms\Gateways;

use App\Contracts\SmsGatewayInterface;
use Illuminate\Support\Str;
use RuntimeException;

class SimulatedSmsGateway implements SmsGatewayInterface
{
    public function send(
        string $phoneNumber,
        string $message
    ): array {
        /*
        |--------------------------------------------------------------------------
        | Simulation Configuration
        |--------------------------------------------------------------------------
        */

        $delay = (int) config(
            'sms.gateway.simulation.delay_ms',
            0
        );

        $accepted = (int) config(
            'sms.gateway.simulation.accepted',
            96
        );

        $rejected = (int) config(
            'sms.gateway.simulation.rejected',
            1
        );

        $failed = (int) config(
            'sms.gateway.simulation.failed',
            2
        );

        $ambiguous = (int) config(
            'sms.gateway.simulation.ambiguous',
            1
        );

        /*
        |--------------------------------------------------------------------------
        | Validate Configuration
        |--------------------------------------------------------------------------
        */

        $probabilities = [
            'accepted' => $accepted,
            'rejected' => $rejected,
            'failed' => $failed,
            'ambiguous' => $ambiguous,
        ];

        foreach ($probabilities as $name => $probability) {
            if ($probability < 0 || $probability > 100) {
                throw new RuntimeException(
                    "SMS simulation probability '{$name}' must be between 0 and 100."
                );
            }
        }

        if ($delay < 0) {
            throw new RuntimeException(
                'SMS simulation delay cannot be negative.'
            );
        }

        $total = array_sum($probabilities);

        if ($total !== 100) {
            throw new RuntimeException(
                "SMS simulation probabilities must total 100. Current total: {$total}."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Simulate Network Latency
        |--------------------------------------------------------------------------
        */

        if ($delay > 0) {
            usleep($delay * 1000);
        }

        /*
        |--------------------------------------------------------------------------
        | Simulation Metadata
        |--------------------------------------------------------------------------
        */

        $metadata = [
            'simulation' => true,
            'message_length' => mb_strlen($message),
            'simulated_at' => now()->toIso8601String(),
        ];

        /*
        |--------------------------------------------------------------------------
        | Generate Gateway Outcome
        |--------------------------------------------------------------------------
        */

        $roll = random_int(1, 100);

        $acceptedThreshold = $accepted;
        $rejectedThreshold = $accepted + $rejected;
        $failedThreshold = $accepted + $rejected + $failed;

        // 1. Accepted
        if ($roll <= $acceptedThreshold) {
            return [
                'accepted' => true,
                'rejected' => false,
                'ambiguous' => false,

                'provider_message_id' => 'SIM-' . Str::uuid(),

                'error' => null,

                'provider_response' => array_merge($metadata, [
                    'status' => 'accepted',
                    'message' => 'Simulated SMS accepted successfully.',
                ]),
            ];
        }

        // 2. Definitively rejected
        if ($roll <= $rejectedThreshold) {
            return [
                'accepted' => false,
                'rejected' => true,
                'ambiguous' => false,

                'provider_message_id' => null,

                'error' => 'Simulated gateway rejection.',

                'provider_response' => array_merge($metadata, [
                    'status' => 'rejected',
                    'message' => 'Simulated gateway rejected the SMS.',
                ]),
            ];
        }

        // 3. Definitive failure before acceptance
        if ($roll <= $failedThreshold) {
            return [
                'accepted' => false,
                'rejected' => false,
                'ambiguous' => false,

                'provider_message_id' => null,

                'error' => 'Simulated gateway failure.',

                'provider_response' => array_merge($metadata, [
                    'status' => 'failed',
                    'message' => 'Simulated request failed before gateway acceptance.',
                ]),
            ];
        }

        // 4. Ambiguous outcome
        // The gateway may have accepted the SMS, but its response was lost.
        return [
            'accepted' => false,
            'rejected' => false,
            'ambiguous' => true,

            'provider_message_id' => null,

            'error' => 'Simulated ambiguous gateway response.',

            'provider_response' => array_merge($metadata, [
                'status' => 'unknown',
                'reason' => 'Simulated response timeout.',
                'message' => 'Gateway acceptance could not be confirmed.',
            ]),
        ];
    }
}
