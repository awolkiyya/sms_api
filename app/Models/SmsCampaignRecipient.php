<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsCampaignRecipient extends Model
{
    use HasUuids;

    public const MAX_ATTEMPTS = 3;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_QUEUED = 'QUEUED';
    public const STATUS_SENT = 'SENT';
    public const STATUS_FAILED = 'FAILED';
    public const STATUS_REJECTED = 'REJECTED';

    protected $table = 'sms_campaign_recipients';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'campaign_id',

        // Historical reference only; no foreign key.
        'annual_trader_id',

        // Historical recipient identity snapshots.
        'tin_snapshot',
        'business_name_snapshot',
        'owner_name_snapshot',

        // Snapshot used to generate the SMS content.
        'unpaid_licenses_count',

        // Actual destination used for SMS delivery.
        'phone_number_snapshot',

        // Delivery information.
        'delivery_status',
        'provider_message_id',
        'error_message',
        'provider_response',
        'queued_at',
        'last_attempted_at',
        'sent_at',
        'failed_at',
        'attempts',
    ];

    protected function casts(): array
    {
        return [
            'unpaid_licenses_count' => 'integer',

            'provider_response' => 'array',

            'queued_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',

            'attempts' => 'integer',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(
            SmsCampaign::class,
            'campaign_id'
        );
    }

    public function isPending(): bool
    {
        return $this->delivery_status === self::STATUS_PENDING;
    }

    public function isQueued(): bool
    {
        return $this->delivery_status === self::STATUS_QUEUED;
    }

    public function isSent(): bool
    {
        return $this->delivery_status === self::STATUS_SENT;
    }

    public function isFailed(): bool
    {
        return $this->delivery_status === self::STATUS_FAILED;
    }

    public function isRejected(): bool
    {
        return $this->delivery_status === self::STATUS_REJECTED;
    }

    public function hasTerminalStatus(): bool
    {
        return in_array(
            $this->delivery_status,
            [
                self::STATUS_SENT,
                self::STATUS_FAILED,
                self::STATUS_REJECTED,
            ],
            true
        );
    }

    public function hasAmbiguousOutcome(): bool
    {
        $providerResponse = $this->provider_response;

        if (!is_array($providerResponse)) {
            return false;
        }

        $deliveryMetadata = $providerResponse['_delivery'] ?? null;

        if (!is_array($deliveryMetadata)) {
            return false;
        }

        return ($deliveryMetadata['ambiguous'] ?? false) === true;
    }

    public function hasDeliveryMetadata(): bool
    {
        return is_array($this->provider_response)
            && isset($this->provider_response['_delivery'])
            && is_array($this->provider_response['_delivery']);
    }

    public function hasExceededRetryLimit(): bool
    {
        return $this->attempts >= self::MAX_ATTEMPTS;
    }

    public function canRetry(): bool
    {
        return $this->isFailed()
            && !$this->hasExceededRetryLimit()
            && !$this->hasAmbiguousOutcome();
    }

    public function isPermanentlyFailed(): bool
    {
        return $this->isRejected()
            || (
                $this->isFailed()
                && (
                    $this->hasExceededRetryLimit()
                    || $this->hasAmbiguousOutcome()
                )
            );
    }

    public function isRetryable(): bool
    {
        return $this->canRetry();
    }
}
