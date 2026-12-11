<?php

use App\Modules\Sms\Controllers\SmsCampaignRetryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SMS Recipient Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/sms/campaign-recipients
|
| Authenticated:
|   POST /sms/campaign-recipients/{recipientId}/retry
|
| Features:
|   - Retry failed SMS campaign recipients
|   - Maximum 3 total sending attempts
|   - SENT and REJECTED recipients cannot be retried
|
| Authentication:
|   Laravel Session + Sanctum Stateful API
|
*/

Route::prefix('sms/campaign-recipients')
    ->name('sms.campaign-recipients.')
    ->middleware('auth:sanctum')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | RETRY FAILED SMS RECIPIENT
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/{recipientId}/retry',
            [SmsCampaignRetryController::class, 'retry']
        )
            ->whereUuid('recipientId')
            ->name('retry');

    });
