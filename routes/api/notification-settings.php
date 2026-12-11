<?php

use App\Modules\NotificationSetting\Controllers\NotificationSettingController;
use Illuminate\Support\Facades\Route;

Route::prefix('notification-settings')
    ->name('notification-settings.')
    ->controller(NotificationSettingController::class)
    ->group(function () {

        Route::get('/', 'index')->name('index');

        Route::post('/', 'store')->name('store');

        Route::get('/{notificationSetting}', 'show')->name('show');

        Route::put('/{notificationSetting}', 'update')->name('update');

        Route::patch('/{notificationSetting}', 'update')->name('partial-update');

        Route::delete('/{notificationSetting}', 'destroy')->name('destroy');

    });
