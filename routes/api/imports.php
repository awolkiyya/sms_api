<?php

use App\Modules\Import\Controllers\ImportController;
use App\Modules\Import\Controllers\ImportUploadController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Import Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/imports
|
| Upload Sessions:
|   POST   /uploads
|   GET    /uploads/{uploadId}
|   POST   /uploads/{uploadId}/chunks/{chunkIndex}
|   POST   /uploads/{uploadId}/complete
|   DELETE /uploads/{uploadId}
|
| Import Batches:
|   GET    /
|   GET    /{batchId}
|   GET    /{batchId}/preview
|
| Authentication:
|   Laravel Sanctum
|
| Authorization:
|   SYSTEM_ADMIN
|
*/

Route::prefix('imports')
    ->name('imports.')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | IMPORT UPLOAD SESSION ROUTES
        |--------------------------------------------------------------------------
        */

        Route::controller(ImportUploadController::class)->group(function () {

            // Create a resumable import upload session.
            Route::post('/uploads', 'store')
                ->name('uploads.store');

            // Get upload session details and chunk progress.
            Route::get('/uploads/{uploadId}', 'show')
                ->whereUuid('uploadId')
                ->name('uploads.show');

            // Upload an individual file chunk.
            Route::post(
                '/uploads/{uploadId}/chunks/{chunkIndex}',
                'uploadChunk'
            )
                ->whereUuid('uploadId')
                ->whereNumber('chunkIndex')
                ->name('uploads.chunks.store');

            // Complete upload and dispatch file assembly.
            Route::post('/uploads/{uploadId}/complete', 'complete')
                ->whereUuid('uploadId')
                ->name('uploads.complete');

            // Discard an eligible upload session.
            Route::delete('/uploads/{uploadId}', 'destroy')
                ->whereUuid('uploadId')
                ->name('uploads.destroy');
        });

        /*
        |--------------------------------------------------------------------------
        | IMPORT BATCH ROUTES
        |--------------------------------------------------------------------------
        */

        Route::controller(ImportController::class)->group(function () {

            // List import batches with filtering and pagination.
            Route::get('/', 'index')
                ->name('index');

            // Get staged import rows for read-only preview.
            Route::get('/{batchId}/preview', 'preview')
                ->whereUuid('batchId')
                ->name('preview');

            // Get import batch details and processing statistics.
            Route::get('/{batchId}', 'show')
                ->whereUuid('batchId')
                ->name('show');
        });
    });
