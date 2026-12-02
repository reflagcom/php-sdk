<?php

// routes/console.php

use Illuminate\Support\Facades\Schedule;

// Optional: keeps request handlers from ever refreshing definitions.
Schedule::command('reflag:refresh')->everyMinute()->withoutOverlapping();

// Sends telemetry buffered in Redis/Memcached/database/DynamoDB caches.
Schedule::command('reflag:flush')->everyMinute()->withoutOverlapping();

// For updates within seconds, run under Supervisor instead of (or alongside) the schedule:
//
// [program:reflag-listen]
// command=php /var/www/artisan reflag:listen
// autorestart=true
// stopsignal=TERM
// stopwaitsecs=15
