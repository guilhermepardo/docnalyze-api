<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The lock expires after 10 minutes, in case a sync dies without releasing it.
Schedule::command('files:sync')->everyFiveMinutes()->withoutOverlapping(10);
