<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsCampaignRecipient extends Model
{
    use HasUuids;

    /*
    |--------------------------------------------------------------------------
    | Maximum Attempts
    |--------------------------------------------------------------------------
    */

    public const MAX_ATTEMPTS = 3;

    /*
    |--------------------------------------------------------------------------
    | Delivery Statuses
    |--------------------------------------------------------------------------
    */

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_SENT = 'SENT';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_REJECTED = 'REJECTED';

    /*
    |--------------------------------------------------------------------------
    | Model Configuration
    |--------------------------------------------------------------------------
    */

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

    /*
    |--------------------------------------------------------------------------
    | Attribute Casting
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'provider_response' => 'array',

            'queued_at' => 'datetime',

            'last_attempted_at' => 'datetime',

            'sent_at' => 'datetime',

            'failed_at' => 'datetime',

            'attempts' => 'integer',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Campaign associated with this recipient.
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(
            SmsCampaign::class,
            'campaign_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Delivery Status Helpers
    |--------------------------------------------------------------------------
    */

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

    /**
     * Determine whether the delivery has a final recorded outcome.
     *
     * QUEUED is deliberately excluded because its gateway outcome
     * may still be unknown.
     */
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

    /*
    |--------------------------------------------------------------------------
    | Gateway Outcome Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Determine whether the gateway outcome is ambiguous.
     *
     * Ambiguous outcomes must never be automatically retried.
     */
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

    /**
     * Determine whether the gateway response contains delivery metadata.
     */
    public function hasDeliveryMetadata(): bool
    {
        return is_array($this->provider_response)
            && isset($this->provider_response['_delivery'])
            && is_array($this->provider_response['_delivery']);
    }

    /*
    |--------------------------------------------------------------------------
    | Retry Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Determine whether the maximum number of attempts has been reached.
     */
    public function hasExceededRetryLimit(): bool
    {
        return $this->attempts >= self::MAX_ATTEMPTS;
    }

    /**
     * Determine whether this recipient is eligible for retry.
     *
     * Only definite FAILED outcomes can be retried.
     *
     * REJECTED recipients are never retried.
     * Ambiguous outcomes are never automatically retried.
     */
    public function canRetry(): bool
    {
        return $this->isFailed()
            && !$this->hasExceededRetryLimit()
            && !$this->hasAmbiguousOutcome();
    }

    /**
     * Determine whether the recipient has permanently failed.
     */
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

    /**
     * Determine whether the recipient is waiting for another attempt.
     */
    public function isRetryable(): bool
    {
        return $this->canRetry();
    }
}
