<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Credentials and endpoint
    |--------------------------------------------------------------------------
    |
    | The secret key of your Reflag environment. It is required unless offline
    | mode is on. Never expose it to the browser.
    |
    */

    'secret_key' => env('REFLAG_SECRET_KEY'),

    'api_base_url' => env('REFLAG_API_BASE_URL'),

    // Defaults to https://front.reflag.com/sse/server, whatever api_base_url is.
    'push_url' => env('REFLAG_PUSH_URL'),

    // No network I/O: reads return defaults and overrides, no telemetry is sent.
    'offline' => env('REFLAG_OFFLINE', false),

    /*
    |--------------------------------------------------------------------------
    | Cache
    |--------------------------------------------------------------------------
    |
    | Flag definitions, buffered telemetry and dedupe markers are shared between
    | requests through this cache store (null = your default store). Redis,
    | Memcached, database or DynamoDB stores also enable buffered telemetry.
    |
    */

    'cache_store' => env('REFLAG_CACHE_STORE'),

    // Seconds after which cached definitions are revalidated in the background.
    'refresh_interval' => 60,

    // Seconds a request waits for another process fetching into an empty cache.
    'cold_start_wait' => 5,

    'fetch_timeout' => 10,

    'fetch_retries' => 3,

    /*
    |--------------------------------------------------------------------------
    | Telemetry
    |--------------------------------------------------------------------------
    |
    | "auto": buffer in the cache when the store supports it, otherwise send at
    | the end of each request. "cache": always buffer (schedule reflag:flush or
    | run reflag:listen). "request": send at the end of each request.
    |
    */

    'telemetry_driver' => env('REFLAG_TELEMETRY_DRIVER', 'auto'),

    'flush_interval' => 10,

    'batch_size' => 100,

    /*
    |--------------------------------------------------------------------------
    | Context
    |--------------------------------------------------------------------------
    |
    | Reads without an explicit context use the signed-in user. Implement
    | Reflag\Contracts\ProvidesReflagContext on your User model to control what
    | is sent, or set "company" to an attribute/relation (e.g. "currentTeam").
    |
    */

    'context' => [
        'resolver' => Reflag\Laravel\AuthContextResolver::class,
        'guard' => null,
        'company' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Overrides
    |--------------------------------------------------------------------------
    |
    | Local values that replace evaluated flags, for development and tests.
    | REFLAG_FLAGS_ENABLED / REFLAG_FLAGS_DISABLED take comma-separated keys.
    |
    */

    'flags_enabled' => env('REFLAG_FLAGS_ENABLED'),

    'flags_disabled' => env('REFLAG_FLAGS_DISABLED'),

    'overrides' => [
        // 'new-dashboard' => true,
        // 'model' => ['name' => 'small'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Startup fallback
    |--------------------------------------------------------------------------
    |
    | Used only when the cache is empty and Reflag is unreachable, for example
    | a fresh deployment during an outage. Drivers: null, "static", "file",
    | "disk", "redis", "s3", "gcs", "azure", or a class name implementing
    | Reflag\Contracts\FlagsFallbackProvider.
    |
    */

    'fallback' => [
        'driver' => env('REFLAG_FALLBACK_DRIVER'),

        // static
        'flags' => [],

        // file
        'directory' => storage_path('reflag'),

        // disk
        'disk' => env('REFLAG_FALLBACK_DISK'),

        // redis (a connection from config/database.php)
        'connection' => env('REFLAG_FALLBACK_REDIS_CONNECTION', 'default'),

        // s3 and gcs
        'bucket' => env('REFLAG_FALLBACK_BUCKET'),

        // azure (container SAS URL with read/create/write permissions)
        'azure_sas_url' => env('REFLAG_FALLBACK_AZURE_SAS_URL'),

        'prefix' => 'reflag/flags-fallback',
    ],

    // Log channel for SDK warnings (null = default channel).
    'log_channel' => env('REFLAG_LOG_CHANNEL'),

];
