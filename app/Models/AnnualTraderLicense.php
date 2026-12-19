<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnualTraderLicense extends Model
{
    use HasUuids;

    /*
    |--------------------------------------------------------------------------
    | Payment Status
    |--------------------------------------------------------------------------
    */

    public const PAYMENT_UNPAID = 'UNPAID';

    public const PAYMENT_PAID = 'PAID';

    /*
    |--------------------------------------------------------------------------
    | Derived Renewal Status
    |--------------------------------------------------------------------------
    */

    public const RENEWAL_RENEWED = 'RENEWED';

    public const RENEWAL_NOT_RENEWED = 'NOT_RENEWED';

    protected $table = 'annual_trader_licenses';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'annual_trader_id',
        'trader_license_id',
        'payment_status',
        'last_payment_import_id',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function annualTrader(): BelongsTo
    {
        return $this->belongsTo(
            AnnualTrader::class,
            'annual_trader_id'
        );
    }

    public function traderLicense(): BelongsTo
    {
        return $this->belongsTo(
            TraderLicense::class,
            'trader_license_id'
        );
    }

    public function lastPaymentImport(): BelongsTo
    {
        return $this->belongsTo(
            ImportBatch::class,
            'last_payment_import_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Status Helpers
    |--------------------------------------------------------------------------
    */

    public function isPaid(): bool
    {
        return $this->payment_status === self::PAYMENT_PAID;
    }

    public function isUnpaid(): bool
    {
        return $this->payment_status === self::PAYMENT_UNPAID;
    }

    /*
    |--------------------------------------------------------------------------
    | Derived Renewal Status
    |--------------------------------------------------------------------------
    */

    public function getRenewalStatusAttribute(): ?string
    {
        return match ($this->payment_status) {
            self::PAYMENT_PAID => self::RENEWAL_RENEWED,
            self::PAYMENT_UNPAID => self::RENEWAL_NOT_RENEWED,
            default => null,
        };
    }

    public function isRenewed(): bool
    {
        return $this->isPaid();
    }

    public function isNotRenewed(): bool
    {
        return $this->isUnpaid();
    }
}
