<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasswordResetOtp extends Model
{
    use HasUuids;

    /**
     * Database table.
     */
    protected $table = 'password_reset_otps';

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
            'attempts' => 'integer',

            // OTP lifecycle
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'used_at' => 'datetime',

            // Password reset authorization lifecycle
            'reset_token_expires_at' => 'datetime',
            'reset_token_used_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Administrator who requested the password reset.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /*
    |--------------------------------------------------------------------------
    | OTP Lifecycle
    |--------------------------------------------------------------------------
    */

    /**
     * Check whether the OTP has expired.
     */
    public function isExpired(): bool
    {
        return $this->expires_at === null
            || $this->expires_at->isPast();
    }

    /**
     * Check whether the OTP has already been used.
     */
    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }

    /**
     * Check whether the OTP has been verified.
     */
    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * Check whether the OTP can still be verified.
     */
    public function isValid(): bool
    {
        return ! $this->isExpired()
            && ! $this->isUsed()
            && ! $this->isVerified()
            && $this->attempts < 5;
    }

    /*
    |--------------------------------------------------------------------------
    | Password Reset Authorization Lifecycle
    |--------------------------------------------------------------------------
    */

    /**
     * Check whether a reset authorization token exists.
     */
    public function hasResetToken(): bool
    {
        return $this->reset_token_hash !== null;
    }

    /**
     * Check whether the reset authorization token has expired.
     */
    public function isResetTokenExpired(): bool
    {
        return $this->reset_token_expires_at === null
            || $this->reset_token_expires_at->isPast();
    }

    /**
     * Check whether the reset authorization token has been used.
     */
    public function isResetTokenUsed(): bool
    {
        return $this->reset_token_used_at !== null;
    }

    /**
     * Check whether the reset authorization token is valid.
     */
    public function isResetTokenValid(): bool
    {
        return $this->hasResetToken()
            && ! $this->isResetTokenExpired()
            && ! $this->isResetTokenUsed()
            && $this->isVerified()
            && ! $this->isUsed()
            && ! $this->isExpired();
    }
}
