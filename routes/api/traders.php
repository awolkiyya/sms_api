<?php

use App\Modules\Trader\Controllers\TraderController;
use App\Modules\Trader\Controllers\TraderExportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Trader Management Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/traders
|
| Authenticated:
|   GET /              List traders
|   GET /export        Export traders
|   GET /{trader}      View trader details
|
| Export query parameters:
|   city (optional)
|   subcity (optional)
|   wereda (optional)
|   search (optional)
|   format (optional: xlsx, csv)
|
| Authentication:
|   Laravel Session + Sanctum Stateful API
|
*/

Route::prefix('traders')
    ->name('traders.')
    ->middleware('auth:sanctum')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | TRADER EXPORT
        |--------------------------------------------------------------------------
        */

        Route::get('/export', [TraderExportController::class, 'export'])
            ->name('export');

        /*
        |--------------------------------------------------------------------------
        | TRADER LISTING AND DETAILS
        |--------------------------------------------------------------------------
        */

        Route::controller(TraderController::class)->group(function () {

            Route::get('/', 'index')
                ->name('index');

            Route::get('/{trader}', 'show')
                ->name('show');

        });

    });
