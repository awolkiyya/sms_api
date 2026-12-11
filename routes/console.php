<?php

use App\Jobs\CleanupImportUploadJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Import Upload Cleanup
|--------------------------------------------------------------------------
|
| Remove expired temporary import uploads daily.
|
*/

Schedule::job(new CleanupImportUploadJob())
    ->daily()
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| SMS Campaign Scheduling
|--------------------------------------------------------------------------
|
| Check for due notification schedules every minute.
| Campaign generation dispatches SMS processing jobs
| to the sms-campaigns queue.
|
*/

Schedule::command('sms:schedule-campaigns')
    ->everyMinute()
    ->withoutOverlapping();
