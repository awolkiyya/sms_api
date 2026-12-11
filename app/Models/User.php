<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use HasUuids;
    use HasRoles;
    use Notifiable;

    /**
     * Spatie permission guard.
     */
    protected $guard_name = 'api';

    /**
     * Mass assignment protection.
     */
    protected $guarded = [
        'id',
    ];

    /**
     * Attribute casting.
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Import Relationships
    |--------------------------------------------------------------------------
    */

    public function createdImportBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class, 'created_by');
    }

    public function verifiedImportBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class, 'verified_by');
    }

    /*
    |--------------------------------------------------------------------------
    | SMS Campaign Relationships
    |--------------------------------------------------------------------------
    */

    public function createdCampaigns(): HasMany
    {
        return $this->hasMany(SmsCampaign::class, 'created_by');
    }

    public function campaignAuditLogs(): HasMany
    {
        return $this->hasMany(CampaignAuditLog::class, 'user_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Password Reset Relationships
    |--------------------------------------------------------------------------
    */

    public function passwordResetOtps(): HasMany
    {
        return $this->hasMany(PasswordResetOtp::class, 'user_id');
    }
}
