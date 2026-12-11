<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnnualTrader extends Model
{
    use HasUuids;

    public const REGISTRATION_ACTIVE = 'ACTIVE';

    public const REGISTRATION_REMOVED = 'REMOVED';

    public const PAYMENT_UNPAID = 'UNPAID';

    public const PAYMENT_PAID = 'PAID';

    protected $table = 'annual_traders';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'annual_period_id',
        'trader_id',
        'registration_status',
        'payment_status',
        'last_payment_import_id',
        'joined_at',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    /**
     * Annual period associated with this registration.
     */
    public function annualPeriod(): BelongsTo
    {
        return $this->belongsTo(
            AnnualPeriod::class,
            'annual_period_id'
        );
    }

    /**
     * Master trader associated with this annual registration.
     */
    public function trader(): BelongsTo
    {
        return $this->belongsTo(
            Trader::class,
            'trader_id'
        );
    }

    /**
     * Import batch that last updated the payment status.
     */
    public function lastPaymentImport(): BelongsTo
    {
        return $this->belongsTo(
            ImportBatch::class,
            'last_payment_import_id'
        );
    }

    /**
     * SMS campaign recipient records for this annual registration.
     */
    public function smsCampaignRecipients(): HasMany
    {
        return $this->hasMany(
            SmsCampaignRecipient::class,
            'annual_trader_id'
        );
    }

    /**
     * Check whether this annual registration is paid.
     */
    public function isPaid(): bool
    {
        return $this->payment_status === self::PAYMENT_PAID;
    }

    /**
     * Check whether this annual registration is unpaid.
     */
    public function isUnpaid(): bool
    {
        return $this->payment_status === self::PAYMENT_UNPAID;
    }

    /**
     * Check whether this registration is active.
     *
     * This is for registration tracking only.
     * It must not be used as an SMS recipient eligibility condition.
     */
    public function isRegistrationActive(): bool
    {
        return $this->registration_status === self::REGISTRATION_ACTIVE;
    }
}
