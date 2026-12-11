<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| API version: v1
|
| Public routes:
| - Login
| - Forgot password
| - Verify password reset OTP
| - Reset password
|
| Protected routes:
| - Dashboard
| - Users
| - Traders
| - Annual periods
| - Annual traders
| - Imports
| - Notification settings
| - SMS campaigns
| - SMS recipients
| - Reports
| - Settings
|
*/

Route::prefix('v1')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Authentication Routes
    |--------------------------------------------------------------------------
    */

    require __DIR__ . '/api/auth.php';

    /*
    |--------------------------------------------------------------------------
    | Protected Routes
    |--------------------------------------------------------------------------
    */

    Route::middleware('auth:sanctum')->group(function () {

        require __DIR__ . '/api/dashboard.php';

        require __DIR__ . '/api/users.php';

        require __DIR__ . '/api/traders.php';

        require __DIR__ . '/api/annual-periods.php';

        require __DIR__ . '/api/annual-traders.php';

        require __DIR__ . '/api/imports.php';

        require __DIR__ . '/api/notification-settings.php';

        require __DIR__ . '/api/sms-campaigns.php';

        require __DIR__ . '/api/sms-recipients.php';

        require __DIR__ . '/api/reports.php';

        require __DIR__ . '/api/settings.php';

    });

});
