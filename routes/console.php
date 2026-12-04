<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('brand-scans:fail-stale')->everyFiveMinutes();
Schedule::command('brand-scans:run-scheduled')->dailyAt('02:00');
Schedule::command('projects:activate-due')->dailyAt('00:05');
