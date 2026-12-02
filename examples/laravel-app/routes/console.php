<?php

use Illuminate\Support\Facades\Schedule;

// Optional: refresh definitions and send buffered telemetry outside of requests.
// Run `php artisan schedule:work` locally, or `php artisan reflag:listen` for push updates.
Schedule::command('reflag:refresh')->everyMinute()->withoutOverlapping();
Schedule::command('reflag:flush')->everyMinute()->withoutOverlapping();
