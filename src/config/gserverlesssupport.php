<?php

declare(strict_types=1);

return [
    // Cloud Tasks configuration, all support Closure values.
    'cloud-tasks' => [
        'via-http'        => !empty(env('CLOUD_TASKS_VIA_HTTP', null)),
        'region'          => env('CLOUD_TASKS_REGION'),
        'service-account' => env('TASK_QUEUE_SERVICE_ACCOUNT', gae_project().'@appspot.gserviceaccount.com'),
        'audience'        => env('OIDC_AUDIENCE'),
    ],

    // Authentication Settings
    'auth' => [
        // @deprecated Configure outbound auth profiles under 'http.auth.hosts' below instead; scheduled for removal in Laravel 14.
        'middleware' => [
            'audience_map_location' => 'auth.middleware.audience',
        ],
        'firebase' => [
            'cookie_name'         => '__identity_session',
            'cookie_httpOnly'     => true,
            'cookie_sameSite'     => 'strict',
            'logout_redirect'     => '/',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Instance-Local Cache Path
    |--------------------------------------------------------------------------
    |
    | Defines the storage path for the 'instance-scoped' cache store.
    |
    | This store provides a local, per-instance cache (living in /tmp) that
    | is NOT shared between serverless instances. It is used internally
    | by this package (for DB sockets, OIDC keys) and is available for
    | your application via: Cache::store('instance-scoped')->get(...);
    |
    */
    'system_cache_path' => env('G_SERVERLESS_SYSTEM_CACHE_PATH', '/tmp/cache/GServerlessSupportLaravel'),

    /*
    |--------------------------------------------------------------------------
    | Outbound HTTP Client Integration
    |--------------------------------------------------------------------------
    |
    | Unified configuration for HttpClientServiceProvider. Controls global
    | default request options, automatic retry of serverless connection
    | timeouts, and outbound telemetry/error reporting for third-party HTTP
    | calls.
    |
    */
    'http' => [
        // Global default request options applied to Laravel's Http client (e.g. timeout, connect_timeout, verify, resolve)
        'options' => [],

        // Automatically retry transient serverless TCP/TLS connect timeouts only by default
        // (HTTP 429/503 retries are opt-in via Http::exponentialRetry() or explicit retry.options overrides)
        'retry' => [
            'enabled' => env('G_SERVERLESS_HTTP_RETRY_ENABLED', true),
            'options' => [
                'retry_on_status'  => [],
                'retry_on_timeout' => true,
            ],
        ],

        // Passively monitor remote TLS certificate expiration during normal HTTPS handshakes
        'tls_monitor' => [
            'enabled'                => env('G_SERVERLESS_HTTP_TLS_MONITOR_ENABLED', true),
            'warning_days'           => (float) env('G_SERVERLESS_HTTP_TLS_MONITOR_WARNING_DAYS', 6),
            'lifetime_fraction'      => (float) env('G_SERVERLESS_HTTP_TLS_MONITOR_LIFETIME_FRACTION', 0.25),
            'check_interval_seconds' => (int) env('G_SERVERLESS_HTTP_TLS_MONITOR_CHECK_INTERVAL', 21600),
            'check_chain'            => env('G_SERVERLESS_HTTP_TLS_MONITOR_CHECK_CHAIN', true),
            'log_level'              => env('G_SERVERLESS_HTTP_TLS_MONITOR_LOG_LEVEL', 'warning'),
            'log_channel'            => env('G_SERVERLESS_HTTP_TLS_MONITOR_LOG_CHANNEL'),

            // Per-host overrides (supports exact hostnames and wildcards like '*.example.com')
            // 'hosts' => [
            //     'legacy-partner.example.com' => [
            //         'warning_days' => 14,
            //     ],
            //     '*.internal.example.com' => [
            //         'enabled' => false,
            //     ],
            // ],
            'hosts' => [],
        ],

        // Automatically report outbound connection drops and upstream 5xx/4xx errors to Error Reporting
        'telemetry' => [
            'enabled'    => env('G_SERVERLESS_HTTP_TELEMETRY_ENABLED', true),
            'report_5xx' => env('G_SERVERLESS_HTTP_REPORT_5XX', true),
            'report_4xx' => [401, 403, 429],

            // Per-host overrides (supports exact hostnames and wildcards like '*.internal.net')
            // 'hosts' => [
            //     'api.example.com' => [
            //         'report_5xx' => true,
            //         'report_4xx' => [400, 401, 403, 429],
            //     ],
            //     '*.internal.net' => [
            //         'report_5xx' => false,
            //     ],
            //     'untracked.example.com' => [
            //         'enabled' => false,
            //     ],
            // ],
            'hosts' => [],
        ],

        // Outbound authentication middleware & declarative per-host auth profiles
        // Legacy config('auth.middleware.audience') is still merged behind 'hosts' for backwards compatibility (@deprecated; removal in Laravel 14).
        'auth' => [
            'enabled' => env('G_SERVERLESS_HTTP_AUTH_ENABLED', true),
            'hosts'   => [],
        ],
    ],
];
