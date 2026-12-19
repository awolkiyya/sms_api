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
     * Annual traders with at least one paid license.
     */
    public function paidAnnualTraders(): HasMany
    {
        return $this->annualTraders()
            ->whereHas('licenses', function ($query) {
                $query->where(
                    'payment_status',
                    'PAID'
                );
            });
    }

    /**
     * Annual traders with at least one unpaid license.
     */
    public function unpaidAnnualTraders(): HasMany
    {
        return $this->annualTraders()
            ->whereHas('licenses', function ($query) {
                $query->where(
                    'payment_status',
                    'UNPAID'
                );
            });
    }

    /*
    |--------------------------------------------------------------------------
    | Import Relationships
    |--------------------------------------------------------------------------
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

    public function smsCampaigns(): HasMany
    {
        return $this->hasMany(
            SmsCampaign::class,
            'annual_period_id'
        );
    }
}
