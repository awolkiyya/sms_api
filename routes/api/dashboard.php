
<?php

use App\Modules\Dashboard\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Dashboard Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/dashboard
|
| Authenticated:
|   GET / 
|
| Query parameters:
|   annual_period_id (optional UUID)
|
| Authentication:
|   Laravel Session + Sanctum Stateful API
|
*/

Route::prefix('dashboard')
    ->name('dashboard.')
    ->controller(DashboardController::class)
    ->middleware('auth:sanctum')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | DASHBOARD SUMMARY
        |--------------------------------------------------------------------------
        */

        Route::get('/', 'index')
            ->name('index');
    });
