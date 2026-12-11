<?php

use App\Modules\AnnualPeriod\Controllers\AnnualPeriodController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Annual Period Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/annual-periods
|
| Authenticated:
|   GET    /annual-periods
|   POST   /annual-periods
|   GET    /annual-periods/{annualPeriod}
|   PUT    /annual-periods/{annualPeriod}
|   PATCH  /annual-periods/{annualPeriod}
|   POST   /annual-periods/{annualPeriod}/activate
|   POST   /annual-periods/{annualPeriod}/close
|   POST   /annual-periods/{annualPeriod}/archive
|
| Authentication:
|   Laravel Session + Sanctum Stateful API
|
*/

Route::middleware('auth:sanctum')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | ANNUAL PERIOD CRUD
    |--------------------------------------------------------------------------
    */

    Route::apiResource(
        'annual-periods',
        AnnualPeriodController::class
    )->only([
        'index',
        'store',
        'show',
        'update',
    ]);

    /*
    |--------------------------------------------------------------------------
    | ANNUAL PERIOD STATUS ACTIONS
    |--------------------------------------------------------------------------
    */

    Route::prefix('annual-periods')
        ->name('annual-periods.')
        ->controller(AnnualPeriodController::class)
        ->group(function () {

            // Activate a draft annual period.
            Route::post('/{annualPeriod}/activate', 'activate')
                ->name('activate');

            // Close an active annual period.
            Route::post('/{annualPeriod}/close', 'close')
                ->name('close');

            // Archive a closed annual period.
            Route::post('/{annualPeriod}/archive', 'archive')
                ->name('archive');
        });
});
