<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnnualTrader extends Model
{
    use HasUuids;

    protected $table = 'annual_traders';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'annual_period_id',
        'trader_id',
    ];

    public function annualPeriod(): BelongsTo
    {
        return $this->belongsTo(
            AnnualPeriod::class,
            'annual_period_id'
        );
    }

    public function trader(): BelongsTo
    {
        return $this->belongsTo(
            Trader::class,
            'trader_id'
        );
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(
            AnnualTraderLicense::class,
            'annual_trader_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Relationships
    |--------------------------------------------------------------------------
    */

    public function paidLicenses(): HasMany
    {
        return $this->licenses()
            ->where(
                'payment_status',
                AnnualTraderLicense::PAYMENT_PAID
            );
    }

    public function unpaidLicenses(): HasMany
    {
        return $this->licenses()
            ->where(
                'payment_status',
                AnnualTraderLicense::PAYMENT_UNPAID
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Renewal Relationships
    |--------------------------------------------------------------------------
    */

    public function renewedLicenses(): HasMany
    {
        return $this->licenses()
            ->where(
                'renewal_status',
                AnnualTraderLicense::RENEWAL_RENEWED
            );
    }

    public function notRenewedLicenses(): HasMany
    {
        return $this->licenses()
            ->where(
                'renewal_status',
                AnnualTraderLicense::RENEWAL_NOT_RENEWED
            );
    }

    public function unknownRenewalLicenses(): HasMany
    {
        return $this->licenses()
            ->whereNull('renewal_status');
    }

    /*
    |--------------------------------------------------------------------------
    | SMS Relationships
    |--------------------------------------------------------------------------
    */

    public function smsCampaignRecipients(): HasMany
    {
        return $this->hasMany(
            SmsCampaignRecipient::class,
            'annual_trader_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Counts
    |--------------------------------------------------------------------------
    */

    public function licenseCount(): int
    {
        return $this->licenses()->count();
    }

    public function paidLicenseCount(): int
    {
        return $this->paidLicenses()->count();
    }

    public function unpaidLicenseCount(): int
    {
        return $this->unpaidLicenses()->count();
    }

    /*
    |--------------------------------------------------------------------------
    | Renewal Counts
    |--------------------------------------------------------------------------
    */

    public function renewedLicenseCount(): int
    {
        return $this->renewedLicenses()->count();
    }

    public function notRenewedLicenseCount(): int
    {
        return $this->notRenewedLicenses()->count();
    }

    public function unknownRenewalLicenseCount(): int
    {
        return $this->unknownRenewalLicenses()->count();
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Status Helpers
    |--------------------------------------------------------------------------
    */

    public function areAllLicensesPaid(): bool
    {
        if ($this->relationLoaded('licenses')) {
            return $this->licenses->isNotEmpty()
                && $this->licenses->every(
                    fn (AnnualTraderLicense $license): bool =>
                        $license->isPaid()
                );
        }

        return $this->licenses()->exists()
            && !$this->licenses()
                ->where(
                    'payment_status',
                    '!=',
                    AnnualTraderLicense::PAYMENT_PAID
                )
                ->exists();
    }

    public function hasUnpaidLicenses(): bool
    {
        if ($this->relationLoaded('licenses')) {
            return $this->licenses->contains(
                fn (AnnualTraderLicense $license): bool =>
                    $license->isUnpaid()
            );
        }

        return $this->unpaidLicenses()->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Renewal Status Helpers
    |--------------------------------------------------------------------------
    */

    public function hasRenewedLicenses(): bool
    {
        return $this->renewedLicenses()->exists();
    }

    public function hasNotRenewedLicenses(): bool
    {
        return $this->notRenewedLicenses()->exists();
    }

    public function hasUnknownRenewalLicenses(): bool
    {
        return $this->unknownRenewalLicenses()->exists();
    }
}
