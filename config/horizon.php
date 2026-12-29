<?php

use Illuminate\Support\Str;

/*
 * Horizon runs the queue worker in Sail's `queue` service. What is left out here comes from the
 * package's defaults. Every job's `$timeout` stays below the supervisor's, which stays below the
 * connection's `retry_after`.
 */

return [

    'domain' => null,

    'path' => 'horizon',

    'use' => 'default',

    'prefix' => env('HORIZON_PREFIX', Str::slug((string) env('APP_NAME', 'laravel'), '_').'_horizon:'),

    // Who may open the dashboard is set in AppServiceProvider.
    'middleware' => ['web'],

    'waits' => [
        'redis:default' => 60,
        'redis:conflicts' => 60,
    ],

    // Minutes. Failed jobs are kept for 7 days, like the rows `queue:prune-failed` deletes.
    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    // Megabytes, of the master process.
    'memory_limit' => 64,

    'defaults' => [
        // Feeds are synced side by side. `balance` off still scales between the two process
        // counts, so both are set to keep the pool from shrinking to one while it is idle.
        'sync' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => false,
            'minProcesses' => 3,
            'maxProcesses' => 3,
            'memory' => 96,
            'timeout' => 60,
            'tries' => 3,
        ],

        // Conflict detection and conflict email. Exactly one process, so that detection never runs
        // while an email is being sent, which could send a conflict twice.
        'conflicts' => [
            'connection' => 'redis',
            'queue' => ['conflicts'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'memory' => 96,
            'timeout' => 60,
            'tries' => 3,
        ],
    ],

    // Every environment gets the supervisors above, so no APP_ENV leaves the queue without workers.
    'environments' => [
        '*' => [],
    ],

];
