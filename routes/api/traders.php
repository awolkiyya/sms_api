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
