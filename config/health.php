<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Readiness thresholds
    |--------------------------------------------------------------------------
    |
    | These were previously read with env() from inside HealthController. That
    | works in development but not in production: once `php artisan config:cache`
    | has run, Laravel stops loading the .env file, env() returns null, and the
    | configured values are silently replaced by the defaults. Anything
    | configurable has to live in a config file for that reason.
    |
    */

    'min_disk_free_percent' => (float) env('HEALTH_MIN_DISK_FREE_PERCENT', 5),

    'disk_cache_seconds' => (int) env('HEALTH_DISK_CACHE_SECONDS', 15),

];
