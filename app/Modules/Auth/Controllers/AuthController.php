<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Requests\ChangePasswordRequest;
use App\Modules\Auth\Requests\ForgotPasswordRequest;
use App\Modules\Auth\Requests\LoginRequest;
use App\Modules\Auth\Requests\ResetPasswordRequest;
use App\Modules\Auth\Requests\VerifyPasswordResetOtpRequest;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Auth\Services\OtpService;
use App\Modules\Auth\Services\PasswordResetService;
use App\Modules\Auth\Services\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly OtpService $otpService,
        private readonly PasswordResetService $passwordResetService,
        private readonly SessionService $sessionService,
    ) {
    }

    /**
     * Authenticate the system administrator using Laravel sessions.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $this->authService->login($request->validated());

        // Regenerate the session ID to prevent session fixation.
        $request->session()->regenerate();

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => $this->sessionService->webUser($request),
        ]);
    }

    /**
     * Request a password-reset OTP.
     */
    public function forgotPassword(
        ForgotPasswordRequest $request
    ): JsonResponse {
        $phoneNumber = $request->validated('phone_number');

        try {
            $user = User::query()
                ->where('phone_number', $phoneNumber)
                ->first();

            if ($user) {
                $this->otpService->sendOtp($user);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Password reset OTP request failed.', [
                'exception' => $exception::class,
            ]);

            throw new RuntimeException(
                'Unable to process your request. Please try again.'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'If the phone number is registered, a verification code will be sent.',
        ]);
    }

    /**
     * Verify the OTP and issue a password-reset token.
     */
    public function verifyResetOtp(
        VerifyPasswordResetOtpRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        $user = User::query()
            ->where('phone_number', $validated['phone_number'])
            ->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'otp' => [
                    'The verification code is invalid or expired.',
                ],
            ]);
        }

        $otpRecord = $this->otpService->verifyOtp(
            $user,
            $validated['otp']
        );

        $result = $this->passwordResetService->issueResetToken(
            $otpRecord
        );

        return response()->json([
            'success' => true,
            'message' => 'Verification successful. You can now reset your password.',
            'data' => [
                'reset_token' => $result['reset_token'],
                'expires_in' => $result['expires_in'],
            ],
        ]);
    }

    /**
     * Reset the administrator password.
     */
    public function resetPassword(
        ResetPasswordRequest $request
    ): JsonResponse {
        $validated = $request->validated();

        $this->passwordResetService->resetPassword(
            $validated['reset_token'],
            $validated['password']
        );

        return response()->json([
            'success' => true,
            'message' => 'Your password has been reset successfully. Please log in again.',
        ]);
    }

    /**
     * Return the authenticated administrator profile.
     */
    public function me(Request $request): JsonResponse
    {
        $result = $this->sessionService->webUser($request);

        if (! $result['user']) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
                'data' => null,
            ], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Authenticated user retrieved successfully.',
            'data' => $result,
        ]);
    }

    /**
     * Return the current session authentication status.
     */
    public function session(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Session information retrieved successfully.',
            'data' => $this->sessionService->sessionInfo($request),
        ]);
    }

    /**
     * Log out the authenticated administrator.
     */
    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'message' => 'Logout successful.',
        ]);
    }

    /**
     * Change the authenticated administrator's password.
     */
    public function changePassword(
        ChangePasswordRequest $request
    ): JsonResponse {
        $this->authService->changePassword(
            $request->user('web'),
            $request->validated()
        );

        // End the current session after a password change.
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully. Please log in again.',
        ]);
    }
}
