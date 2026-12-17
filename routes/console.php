<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('features.brand_protection', false)) {
    Schedule::command('brand-scans:fail-stale')->everyFiveMinutes();
    Schedule::command('brand-scans:run-scheduled')->dailyAt('02:00');
}

Schedule::command('audit-logs:prune')->dailyAt('03:00');
Schedule::command('breach-checks:prune')->dailyAt('03:15');
Schedule::command('profile-change-requests:prune-attachments')->dailyAt('03:30');
Schedule::command('attendances:prune-photos')->dailyAt('03:45');
