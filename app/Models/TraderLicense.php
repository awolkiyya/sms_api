<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TraderLicense extends Model
{
    use HasUuids;

    protected $table = 'trader_licenses';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'trader_id',
        'license_number',
        'business_name',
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

    public function trader(): BelongsTo
    {
        return $this->belongsTo(
            Trader::class,
            'trader_id'
        );
    }

    public function annualTraderLicenses(): HasMany
    {
        return $this->hasMany(
            AnnualTraderLicense::class,
            'trader_license_id'
        );
    }
}
