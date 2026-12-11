<?php

namespace App\Modules\Auth\Services;

use App\Models\PasswordResetOtp;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class OtpService
{
    private const OTP_LENGTH = 6;

    private const OTP_EXPIRY_MINUTES = 5;

    private const MAX_ATTEMPTS = 5;

    private const RESEND_COOLDOWN_SECONDS = 60;

    /**
     * Generate, store and send a password-reset OTP.
     */
    public function sendOtp(User $user): void
    {
        $phoneNumber = $user->phone_number;

        if (empty($phoneNumber)) {
            throw new RuntimeException(
                'No registered phone number is available.'
            );
        }

        $cooldownKey = $this->cooldownKey($user);

        /*
         * Atomically prevent simultaneous OTP requests.
         *
         * The configured Laravel cache driver must support
         * atomic cache operations.
         */
        if (! Cache::add(
            $cooldownKey,
            true,
            now()->addSeconds(self::RESEND_COOLDOWN_SECONDS)
        )) {
            throw ValidationException::withMessages([
                'phone_number' => [
                    'Please wait before requesting another verification code.',
                ],
            ]);
        }

        $otp = $this->generateOtp();

        $otpRecord = null;

        try {
            /*
             * Store the OTP hash and invalidate previous
             * unused OTP records.
             */
            $otpRecord = DB::transaction(function () use ($user, $otp) {

                // Lock the administrator row to serialize OTP requests.
                User::query()
                    ->whereKey($user->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                PasswordResetOtp::query()
                    ->where('user_id', $user->id)
                    ->whereNull('used_at')
                    ->update([
                        'used_at' => now(),
                        'updated_at' => now(),
                    ]);

                return PasswordResetOtp::create([
                    'user_id' => $user->id,
                    'phone_number' => $user->phone_number,
                    'otp_hash' => Hash::make($otp),
                    'attempts' => 0,
                    'expires_at' => now()->addMinutes(
                        self::OTP_EXPIRY_MINUTES
                    ),
                ]);
            });

            /*
             * Send the same OTP that was stored as a hash.
             *
             * Reuse the existing Dagu SMS integration.
             * Do not use SmsService::sendOtp(), because that
             * method generates a different OTP.
             */
            $message =
                "Your Adama City Trade SMS password reset code is {$otp}. "
                . "This code expires in 5 minutes. "
                . "Do not share this code with anyone.";

            $response = app(SmsService::class)->sendByPhone(
                $phoneNumber,
                $message
            );

            /*
             * SmsService returns status = failed when
             * the SMS gateway request is unsuccessful.
             */
            if (($response['status'] ?? 'failed') !== 'success') {
                throw new RuntimeException(
                    'The SMS gateway could not accept the OTP message.'
                );
            }

        } catch (Throwable $exception) {

            /*
             * Invalidate the OTP if SMS sending fails.
             */
            if ($otpRecord !== null) {
                $otpRecord->delete();
            }

            Cache::forget($cooldownKey);

            throw new RuntimeException(
                'Unable to send the password reset code. Please try again.',
                previous: $exception
            );
        }
    }

    /**
     * Verify the submitted OTP.
     */
    public function verifyOtp(
        User $user,
        string $otp
    ): PasswordResetOtp {

        $result = DB::transaction(function () use ($user, $otp) {

            $otpRecord = PasswordResetOtp::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->whereNull('verified_at')
                ->latest()
                ->lockForUpdate()
                ->first();

            if (! $otpRecord) {
                return [
                    'success' => false,
                    'message' => 'The verification code is invalid or expired.',
                ];
            }

            if ($otpRecord->isExpired()) {
                return [
                    'success' => false,
                    'message' => 'The verification code has expired.',
                ];
            }

            if ($otpRecord->attempts >= self::MAX_ATTEMPTS) {
                return [
                    'success' => false,
                    'message' => 'Maximum verification attempts exceeded.',
                ];
            }

            /*
             * Increment attempts before checking the OTP.
             *
             * Returning a failure result commits the increment.
             * Throwing inside this transaction would roll it back.
             */
            $otpRecord->increment('attempts');

            if (! Hash::check($otp, $otpRecord->otp_hash)) {
                return [
                    'success' => false,
                    'message' => 'The verification code is incorrect.',
                ];
            }

            $otpRecord->update([
                'verified_at' => now(),
            ]);

            return [
                'success' => true,
                'record' => $otpRecord->fresh(),
            ];
        });

        if (! $result['success']) {
            throw ValidationException::withMessages([
                'otp' => [$result['message']],
            ]);
        }

        return $result['record'];
    }

    /**
     * Generate a cryptographically secure six-digit OTP.
     */
    private function generateOtp(): string
    {
        return str_pad(
            (string) random_int(0, 999999),
            self::OTP_LENGTH,
            '0',
            STR_PAD_LEFT
        );
    }

    /**
     * Generate a user-specific resend cooldown key.
     */
    private function cooldownKey(User $user): string
    {
        return 'password-reset-otp-cooldown:' . $user->id;
    }
}
