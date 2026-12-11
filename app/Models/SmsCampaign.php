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
        'status',
        'started_at',
        'completed_at',
        'failed_at',
        'total_recipients',
        'total_queued',
        'total_sent',
        'total_failed',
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

            'total_recipients' => 'integer',

            'total_queued' => 'integer',

            'total_sent' => 'integer',

            'total_failed' => 'integer',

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
     * Check whether the campaign can be processed.
     */
    public function canBeProcessed(): bool
    {
        return in_array(
            $this->status,
            [
                self::STATUS_DRAFT,
                self::STATUS_SCHEDULED,
            ],
            true
        );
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
}
