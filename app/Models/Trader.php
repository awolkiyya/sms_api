<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Trader extends Model
{
    use HasUuids;

    protected $table = 'traders';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'tin',
        'business_name',
        'owner_name',
        'phone_number',

        // Business location
        'city',
        'subcity',
        'wereda',

        'last_imported_at',
    ];

    protected function casts(): array
    {
        return [
            'last_imported_at' => 'datetime',
        ];
    }

    /**
     * Annual registrations belonging to this trader.
     */
    public function annualTraders(): HasMany
    {
        return $this->hasMany(
            AnnualTrader::class,
            'trader_id',
            'id'
        );
    }

    /**
     * SMS campaign recipients associated with this trader
     * through annual trader registrations.
     */
    public function smsCampaignRecipients(): HasManyThrough
    {
        return $this->hasManyThrough(
            SmsCampaignRecipient::class,
            AnnualTrader::class,
            'trader_id',
            'annual_trader_id',
            'id',
            'id'
        );
    }
}
