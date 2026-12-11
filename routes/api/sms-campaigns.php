<?php

use App\Modules\Sms\Controllers\SmsCampaignController;
use App\Modules\Sms\Controllers\SmsCampaignRetryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SMS Campaign Routes
|--------------------------------------------------------------------------
|
| Base URL: /api/v1/sms/campaigns
|
| Features:
|   - List SMS campaigns and their statistics.
|   - Retry eligible failed recipients.
|   - Recover failed campaigns that have no recipient records.
|
| Campaign workflow:
|   - Campaigns are created automatically.
|   - Campaigns are processed automatically.
|   - Recipients are selected automatically.
|   - SMS messages are sent through queued jobs.
|   - Campaign statistics are updated automatically.
|
| Retry workflow:
|   - Only FAILED recipients are eligible.
|   - REJECTED recipients are excluded.
|   - Maximum of 3 total attempts per recipient.
|   - Retry requests are processed through queued jobs.
|
| Recovery workflow:
|   - Only FAILED campaigns can be recovered.
|   - Campaign must have zero recipient records.
|   - Recovery must be handled transactionally.
|   - Duplicate recovery requests must be prevented.
|
| Restrictions:
|   - No manual campaign creation.
|   - No manual campaign processing.
|   - No manual campaign cancellation.
|   - No individual campaign recipient listing endpoint.
|
*/

Route::prefix('sms/campaigns')
    ->name('sms.campaigns.')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | List Campaigns
        |--------------------------------------------------------------------------
        |
        | GET /api/v1/sms/campaigns
        |
        | Returns paginated campaign history, statistics,
        | and retry/recovery eligibility.
        |
        */

        Route::get('/', [SmsCampaignController::class, 'index'])
            ->name('index');

        /*
        |--------------------------------------------------------------------------
        | Retry Failed Campaign Recipients
        |--------------------------------------------------------------------------
        |
        | POST /api/v1/sms/campaigns/{campaignId}/retry-failed
        |
        | Retries only recipients that:
        |   - Have FAILED delivery status.
        |   - Have fewer than 3 total attempts.
        |
        | REJECTED and retry-exhausted recipients are excluded.
        |
        */

        Route::post('/{campaignId}/retry-failed', [
            SmsCampaignRetryController::class,
            'retryCampaign',
        ])
            ->whereUuid('campaignId')
            ->name('retry-failed');

        /*
        |--------------------------------------------------------------------------
        | Recover Failed Campaign
        |--------------------------------------------------------------------------
        |
        | POST /api/v1/sms/campaigns/{campaignId}/recover
        |
        | Recovers a failed campaign only when no recipient
        | records were created.
        |
        */

        Route::post('/{campaignId}/recover', [
            SmsCampaignRetryController::class,
            'recoverCampaign',
        ])
            ->whereUuid('campaignId')
            ->name('recover');
    });