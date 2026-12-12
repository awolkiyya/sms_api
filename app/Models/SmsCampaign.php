<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmsCampaign extends Model
{
    use HasUuids;

    /*
    |--------------------------------------------------------------------------
    | Campaign Types
    |--------------------------------------------------------------------------
    */

    public const TYPE_PAYMENT_REMINDER = 'PAYMENT_REMINDER';

    public const TYPE_PENALTY_NOTICE = 'PENALTY_NOTICE';

    /*
    |--------------------------------------------------------------------------
    | Recipient Filters
    |--------------------------------------------------------------------------
    */

    public const FILTER_ALL = 'ALL';

    public const FILTER_UNPAID = 'UNPAID';

    /*
    |--------------------------------------------------------------------------
    | Campaign Statuses
    |--------------------------------------------------------------------------
    */

    public const STATUS_DRAFT = 'DRAFT';

    public const STATUS_SCHEDULED = 'SCHEDULED';

    public const STATUS_PROCESSING = 'PROCESSING';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_CANCELLED = 'CANCELLED';

    /*
    |--------------------------------------------------------------------------
    | Model Configuration
    |--------------------------------------------------------------------------
    */

    protected $table = 'sms_campaigns';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'annual_period_id',
        'title',
        'campaign_type',
        'recipient_filter',
        'message_body',
        'scheduled_at',

        // Notification scheduling.
        'notification_setting_id',
        'notification_scheduled_time',

        // Campaign lifecycle.
        'status',
        'started_at',
        'completed_at',
        'failed_at',

        // Recipient generation lifecycle.
        'recipient_generation_started_at',
        'recipients_generated_at',
        'generation_lock_token',
        'generation_lock_expires_at',

        // Batch reservation.
        'active_batch_token',
        'active_batch_id',
        'batch_dispatching_at',

        // Statistics.
        'total_recipients',
        'total_queued',
        'total_sent',
        'total_failed',

        // Additional metadata.
        'settings',
        'created_by',
    ];

    /*
    |--------------------------------------------------------------------------
    | Attribute Casting
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',

            'started_at' => 'datetime',

            'completed_at' => 'datetime',

            'failed_at' => 'datetime',

            // Recipient generation.
            'recipient_generation_started_at' => 'datetime',
            'recipients_generated_at' => 'datetime',
            'generation_lock_token' => 'string',
            'generation_lock_expires_at' => 'datetime',

            // Notification scheduling.
            'notification_setting_id' => 'integer',
            'notification_scheduled_time' => 'string',

            // Batch reservation.
            'active_batch_token' => 'string',
            'active_batch_id' => 'string',
            'batch_dispatching_at' => 'datetime',

            // Statistics.
            'total_recipients' => 'integer',
            'total_queued' => 'integer',
            'total_sent' => 'integer',
            'total_failed' => 'integer',

            // Additional metadata.
            'settings' => 'array',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Annual period associated with this campaign.
     */
    public function annualPeriod(): BelongsTo
    {
        return $this->belongsTo(AnnualPeriod::class);
    }

    /**
     * Staff member who created the campaign.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Recipients included in this campaign.
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(
            SmsCampaignRecipient::class,
            'campaign_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Campaign Type Helpers
    |--------------------------------------------------------------------------
    */

    public function isPaymentReminder(): bool
    {
        return $this->campaign_type === self::TYPE_PAYMENT_REMINDER;
    }

    public function isPenaltyNotice(): bool
    {
        return $this->campaign_type === self::TYPE_PENALTY_NOTICE;
    }

    /*
    |--------------------------------------------------------------------------
    | Campaign Status Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Determine whether this campaign can start processing.
     *
     * Failed campaigns must be reconciled before they can resume.
     */
    public function canBeProcessed(): bool
    {
        if (!in_array(
            $this->status,
            [
                self::STATUS_DRAFT,
                self::STATUS_SCHEDULED,
            ],
            true
        )) {
            return false;
        }

        if (
            $this->scheduled_at !== null
            && $this->scheduled_at->isFuture()
        ) {
            return false;
        }

        return true;
    }

    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * Determine whether a recipient batch is reserved.
     */
    public function hasActiveBatch(): bool
    {
        return $this->active_batch_token !== null;
    }

    /**
     * Determine whether recipient generation has completed.
     */
    public function isRecipientGenerationComplete(): bool
    {
        return $this->recipients_generated_at !== null;
    }

    /**
     * Determine whether the generation lease is currently valid.
     */
    public function hasGenerationLock(): bool
    {
        return $this->generation_lock_token !== null
            && $this->generation_lock_expires_at !== null
            && $this->generation_lock_expires_at->isFuture();
    }

    /**
     * Determine whether the generation lease has expired.
     */
    public function isGenerationLockExpired(): bool
    {
        if ($this->generation_lock_token === null) {
            return false;
        }

        return $this->generation_lock_expires_at === null
            || $this->generation_lock_expires_at->isPast();
    }

    /**
     * Determine whether recipient generation is currently running.
     */
    public function isGeneratingRecipients(): bool
    {
        return !$this->isRecipientGenerationComplete()
            && $this->hasGenerationLock();
    }

    /**
     * Determine whether the campaign has started execution.
     */
    public function hasStarted(): bool
    {
        return $this->started_at !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | Notification Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Determine whether this campaign was generated automatically
     * by a notification setting.
     */
    public function isNotificationCampaign(): bool
    {
        return $this->notification_setting_id !== null;
    }

    /**
     * Get the configured daily notification sending time.
     */
    public function getNotificationScheduledTime(): ?string
    {
        if ($this->notification_scheduled_time === null) {
            return null;
        }

        return substr(
            (string) $this->notification_scheduled_time,
            0,
            5
        );
    }

    /**
     * Get the notification setting identifier.
     */
    public function getNotificationSettingId(): ?int
    {
        return $this->notification_setting_id;
    }

    /*
    |--------------------------------------------------------------------------
    | Campaign Statistics Helpers
    |--------------------------------------------------------------------------
    */

    public function getPendingCount(): int
    {
        return $this->recipients()
            ->where(
                'delivery_status',
                SmsCampaignRecipient::STATUS_PENDING
            )
            ->count();
    }

    public function getQueuedCount(): int
    {
        return $this->recipients()
            ->where(
                'delivery_status',
                SmsCampaignRecipient::STATUS_QUEUED
            )
            ->count();
    }

    public function getSentCount(): int
    {
        return $this->recipients()
            ->where(
                'delivery_status',
                SmsCampaignRecipient::STATUS_SENT
            )
            ->count();
    }

    /**
     * Failed includes both FAILED and REJECTED recipients.
     */
    public function getFailedCount(): int
    {
        return $this->recipients()
            ->whereIn(
                'delivery_status',
                [
                    SmsCampaignRecipient::STATUS_FAILED,
                    SmsCampaignRecipient::STATUS_REJECTED,
                ]
            )
            ->count();
    }

    /**
     * Get recipients that are not yet resolved.
     */
    public function getUnresolvedCount(): int
    {
        return $this->getPendingCount() + $this->getQueuedCount();
    }
}
