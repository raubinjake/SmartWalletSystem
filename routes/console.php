<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Drives the auto-retry feature: dispatch due payment retries once a minute.
// In production run `* * * * * php artisan schedule:run`; in dev `php artisan schedule:work`.
Schedule::command('payments:process-retries')->everyMinute()->withoutOverlapping();
