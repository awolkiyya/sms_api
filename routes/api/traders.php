<?php

use App\Modules\Trader\Controllers\AnnualTraderController;
use App\Modules\Trader\Controllers\TraderController;
use App\Modules\Trader\Controllers\TraderExportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Trader Management Routes
|--------------------------------------------------------------------------
|
| Base URLs:
| /api/v1/traders
| /api/v1/annual-traders
|
| Authentication is inherited from routes/api.php.
|
*/

Route::prefix('traders')
    ->name('traders.')
    ->group(function () {

        // Export traders
        Route::get('/export', [TraderExportController::class, 'export'])
            ->name('export');

        // List and view traders
        Route::controller(TraderController::class)->group(function () {

            Route::get('/', 'index')
                ->name('index');

            Route::get('/{trader}', 'show')
                ->name('show');
        });
    });

/*
|--------------------------------------------------------------------------
| Annual Trader Management Routes
|--------------------------------------------------------------------------
*/

Route::prefix('annual-traders')
    ->name('annual-traders.')
    ->controller(AnnualTraderController::class)
    ->group(function () {

        // Cursor-paginated annual traders
        Route::get('/', 'index')
            ->name('index');

        // Annual trader details and individual licenses
        Route::get('/{annualTrader}', 'show')
            ->name('show');
    });
