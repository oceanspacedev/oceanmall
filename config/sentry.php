<?php

declare(strict_types=1);

use App\Support\ErrorReport;

/*
 * Error reports to Sentry (organisation developer-hof, project oceanmall-web), for the server and, through
 * the page's `error-reports` meta tag, the storefront in the browser. No DSN, nothing is sent.
 *
 * Buyers are told their data goes to payment and courier providers only: what the SDK collects is
 * switched off here, and App\Support\ErrorReport writes every report anew before it leaves.
 */
return [

    'dsn' => env('SENTRY_LARAVEL_DSN'),

    'release' => env('SENTRY_RELEASE', ErrorReport::release(dirname(__DIR__).'/.git')),

    // Staging runs with APP_ENV=local, and a developer's machine has no DSN.
    'environment' => env('SENTRY_ENVIRONMENT', env('APP_ENV') === 'production' ? 'production' : 'staging'),

    'before_send' => [ErrorReport::class, 'clean'],
    'before_send_transaction' => [ErrorReport::class, 'drop'],
    'before_send_log' => [ErrorReport::class, 'drop'],
    'before_send_metric' => [ErrorReport::class, 'drop'],

    // Errors only. Traces would need their own cleaning (spans carry URLs and SQL).
    'traces_sample_rate' => null,

    // Couriers and payment providers get no Sentry headers.
    'trace_propagation_targets' => [],

    'data_collection' => [
        'user_info' => false,
        'cookies' => ['mode' => 'off'],
        'http_headers' => ['request' => ['mode' => 'allowList', 'terms' => ['user-agent']], 'response' => ['mode' => 'off']],
        'http_bodies' => [],
        'url_query_params' => ['mode' => 'off'],
        'database_query_data' => false,
        'queues' => false,
        'gen_ai' => ['inputs' => false, 'outputs' => false],
        'stack_frame_variables' => false,
    ],

    // Cache keys hold emails and addresses (rate limits, destination searches), log lines anything.
    'breadcrumbs' => ['cache' => false, 'logs' => false],

    // The request that failed waits for its report: a slow Sentry must not hold web workers.
    'http_connect_timeout' => 1,
    'http_timeout' => 2,

    'agent_setup_complete' => true,

];
