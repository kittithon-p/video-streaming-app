<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\CleanupFailedUploadsJob;

Artisan::command('inspire', function () {
    $this->comment(\Illuminate\Foundation\Inspiring::quote());
});

Schedule::job(CleanupFailedUploadsJob::class)
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('log:clear --keep=7')
    ->daily()
    ->at('03:00');
