<?php

use App\Modules\Auth\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Authentication Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/auth
|
| Public:
|   POST /login
|   POST /forgot-password
|   POST /verify-reset-otp
|   POST /reset-password
|
| Authenticated:
|   GET  /me
|   GET  /session
|   POST /logout
|   POST /change-password
|
| Authentication:
|   Laravel Session + Sanctum Stateful API
|
*/

Route::prefix('auth')
    ->name('auth.')
    ->controller(AuthController::class)
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | LOGIN
        |--------------------------------------------------------------------------
        */

        Route::post('/login', 'login')
            ->middleware('throttle:login')
            ->name('login');

        /*
        |--------------------------------------------------------------------------
        | PASSWORD RECOVERY
        |--------------------------------------------------------------------------
        */

        Route::post('/forgot-password', 'forgotPassword')
            ->middleware('throttle:password-reset-otp')
            ->name('forgot-password');

        Route::post('/verify-reset-otp', 'verifyResetOtp')
            ->middleware('throttle:password-reset-verify')
            ->name('verify-reset-otp');

        Route::post('/reset-password', 'resetPassword')
            ->middleware('throttle:password-reset-verify')
            ->name('reset-password');

        /*
        |--------------------------------------------------------------------------
        | AUTHENTICATED SESSION ROUTES
        |--------------------------------------------------------------------------
        */

        Route::middleware('auth:sanctum')->group(function () {

            // Current authenticated administrator.
            Route::get('/me', 'me')
                ->name('me');

            // Current session status.
            Route::get('/session', 'session')
                ->name('session');

            // End current authenticated session.
            Route::post('/logout', 'logout')
                ->name('logout');

            // Change authenticated administrator password.
            Route::post('/change-password', 'changePassword')
                ->name('change-password');
        });
    });
