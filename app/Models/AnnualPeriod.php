<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnnualPeriod extends Model
{
    use HasUuids;

    protected $table = 'annual_periods';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'name',
        'year',
        'start_date',
        'end_date',
        'status',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Annual Trader Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * All trader records registered for this annual period.
     */
    public function annualTraders(): HasMany
    {
        return $this->hasMany(
            AnnualTrader::class,
            'annual_period_id'
        );
    }

    /**
     * Traders whose registration is currently active.
     */
    public function activeAnnualTraders(): HasMany
    {
        return $this->annualTraders()
            ->where('registration_status', 'ACTIVE');
    }

    /**
     * Active traders who have paid for this annual period.
     */
    public function paidAnnualTraders(): HasMany
    {
        return $this->activeAnnualTraders()
            ->where('payment_status', 'PAID');
    }

    /**
     * Active traders who have not paid for this annual period.
     */
    public function unpaidAnnualTraders(): HasMany
    {
        return $this->activeAnnualTraders()
            ->where('payment_status', 'UNPAID');
    }

    /*
    |--------------------------------------------------------------------------
    | Import Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * All Trade Office import batches associated with this annual period.
     */
    public function importBatches(): HasMany
    {
        return $this->hasMany(
            ImportBatch::class,
            'annual_period_id'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | SMS Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * All SMS campaigns associated with this annual period.
     */
    public function smsCampaigns(): HasMany
    {
        return $this->hasMany(
            SmsCampaign::class,
            'annual_period_id'
        );
    }
}
