<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            // BLPOP on `queues:{name}:notify`, which every push writes to, so an
            // idle worker wakes the moment a job lands instead of after its
            // `sleep` — every chat frame is a queued broadcast on `default`. Never
            // 0 (blocks for ever; a SIGTERM waits for the next job). The
            // supervisors on this connection run `sleep => 0` in horizon.php, or
            // the sleep after an empty pop brings the delay back.
            // `QueueWakeLatencyTest` holds both.
            'block_for' => 5,
            'after_commit' => false,
        ],

        /*
        | The connection the LONG supervisors pop with (maintenance, compliance,
        | community in `config/horizon.php`).
        |
        | ⚠️ `retry_after` MUST EXCEED THE LONGEST `timeout` OF EVERY WORKER THAT
        | POPS WITH IT. Redis hands a reserved job back to the queue once
        | `retry_after` has passed, whether or not the first worker is still on it.
        | At the 90 seconds above, a nine-minute sweep was re-released at 1:30; the
        | next pop found `attempts = 2` against `tries: 1` and wrote a
        | MaxAttemptsExceeded row to `failed_jobs` — and fired `failed()` — while
        | the original was still running. Every long job, every night.
        |
        | Why a second connection rather than raising the one above: the reserved
        | deadline is computed by the connection that POPS (`RedisQueue::
        | retrieveNextJob()` reads its own `retryAfter`), so the short queues keep
        | their 90-second recovery after a hard-killed worker — a payment callback
        | orphaned by an OOM is back in 90 seconds, not half an hour. And for the
        | same reason nothing that DISPATCHES needs to name this connection: both
        | read the same Redis keys (`queues:{name}`), so `onQueue('maintenance')`
        | on `redis` lands where these workers look.
        |
        | Literal, not `env()`: an override below the longest supervisor timeout
        | reintroduces the defect silently. `QueueTimeoutInvariantTest` holds it.
        */
        'redis-long' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'maintenance',
            'retry_after' => 1900,
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
