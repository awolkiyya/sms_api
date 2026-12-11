<?php

namespace App\Modules\Auth\Services;

use App\Models\PasswordResetOtp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PasswordResetService
{
    private const RESET_TOKEN_EXPIRY_MINUTES = 10;

    /**
     * Issue a temporary password-reset authorization token
     * after successful OTP verification.
     *
     * @return array{reset_token: string, expires_in: int}
     */
    public function issueResetToken(PasswordResetOtp $otpRecord): array
    {
        $resetToken = bin2hex(random_bytes(32));

        DB::transaction(function () use ($otpRecord, $resetToken) {

            $otp = PasswordResetOtp::query()
                ->whereKey($otpRecord->id)
                ->lockForUpdate()
                ->first();

            if (
                ! $otp
                || ! $otp->isVerified()
                || $otp->isUsed()
                || $otp->isExpired()
                || $otp->hasResetToken()
            ) {
                throw ValidationException::withMessages([
                    'otp' => [
                        'The verification session is invalid, expired, or already used.',
                    ],
                ]);
            }

            $otp->update([
                'reset_token_hash' => hash('sha256', $resetToken),
                'reset_token_expires_at' => now()->addMinutes(
                    self::RESET_TOKEN_EXPIRY_MINUTES
                ),
                'reset_token_used_at' => null,
            ]);
        });

        return [
            'reset_token' => $resetToken,
            'expires_in' => self::RESET_TOKEN_EXPIRY_MINUTES * 60,
        ];
    }

    /**
     * Reset the administrator password using a valid reset token.
     */
    public function resetPassword(
        string $resetToken,
        string $password
    ): void {

        $tokenHash = hash('sha256', $resetToken);

        DB::transaction(function () use ($tokenHash, $password) {

            $otp = PasswordResetOtp::query()
                ->where('reset_token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $otp || ! $otp->isResetTokenValid()) {
                throw ValidationException::withMessages([
                    'reset_token' => [
                        'The password reset token is invalid, expired, or already used.',
                    ],
                ]);
            }

            /*
             * Lock the administrator account before changing
             * the password or revoking access tokens.
             */
            $user = User::query()
                ->whereKey($otp->user_id)
                ->lockForUpdate()
                ->first();

            if (! $user) {
                throw ValidationException::withMessages([
                    'reset_token' => [
                        'The password reset session is invalid.',
                    ],
                ]);
            }

            /*
             * User model uses the Laravel hashed cast.
             * Assign plaintext here; Laravel hashes it automatically.
             */
            $user->password = $password;
            $user->save();

            /*
             * Consume the current OTP and reset token.
             */
            $otp->update([
                'used_at' => now(),
                'reset_token_used_at' => now(),
            ]);

            /*
             * Invalidate all other outstanding OTP records
             * for this administrator.
             */
            PasswordResetOtp::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->update([
                    'used_at' => now(),
                    'updated_at' => now(),
                ]);

            /*
             * Revoke all existing Sanctum tokens.
             * The administrator must log in again.
             */
            $user->tokens()->delete();
        });
    }
}
