<?php

use App\Modules\Trader\Controllers\TraderController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Trader Management Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/traders
|
| Authenticated:
|   GET    /traders
|   GET    /traders/{trader}
|
| Features:
|   - Paginated trader listing
|   - Search by TIN, business name, owner name, and phone number
|   - Filter by annual period
|   - Filter by payment status
|   - Filter by annual registration status
|   - View trader details and annual payment history
|
| Data Management:
|   Trader records are created and updated exclusively through
|   official Trade Office imports.
|
| Authentication:
|   Laravel Session + Sanctum Stateful API
|
*/

Route::middleware('auth:sanctum')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | TRADER LISTING AND DETAILS
    |--------------------------------------------------------------------------
    */

    Route::apiResource(
        'traders',
        TraderController::class
    )->only([
        'index',
        'show',
    ]);

});
