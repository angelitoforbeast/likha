<?php

use App\Services\OrderEncode\EncodeScaling;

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

    // Ang connection ng queue na "chatbot" at ng "chatblast" / "chatblast-high" (Horizon sa Redis). Kapag wala, ang default
    // (database sa server): ang paglipat at ang pagbalik ay env lang, walang deploy.
    'chatbot_connection' => env('CHATBOT_QUEUE_CONNECTION', env('QUEUE_CONNECTION', 'database')),
    'chatblast_connection' => env('CHATBLAST_QUEUE_CONNECTION', env('QUEUE_CONNECTION', 'database')),

    // Ang order encode at Astra sa sariling Horizon (EncodeScaling): off (default, database gaya ng dati), standby o on.
    'encode_scaling' => EncodeScaling::state(env('ENCODE_SCALING')),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis", "null"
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
            // CRITICAL: retry_after must be LARGER than the longest job's $timeout.
            // Otherwise queue manager will re-release "stuck" jobs to other workers,
            // causing race conditions (multiple workers processing same job).
            // ProcessJntUploadV2 has $timeout=1800 (30 min) — kaya 1900s ang lagay
            // dito (slight buffer). Pag may bago job na mas matagal pa, bumpan pa.
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 1900),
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
            // Mas mahaba sa pinakamahabang job ng chatbot at chatblast (300 s): ang 90 ay magpapatakbo nang dalawang beses.
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 400),
            // Blocking pop: kinukuha ng worker ang job sa loob ng ms, hindi pagkatapos ng sleep. 0 = polling gaya ng dati (null,
            // dahil ang 0 sa blpop ay naghihintay nang walang hanggan). Ang read_write_timeout (database.php) ay laging mas mataas.
            'block_for' => max(0, (int) env('REDIS_QUEUE_BLOCK_FOR', 5)) ?: null,
            'after_commit' => false,
        ],

        // Ang encode at Astra (EncodeScaling) sa parehong Redis server. Hiwalay sa "redis": mas mahaba ang job dito kaysa sa
        // retry_after ng chatbot. after_commit: gaya ng database queue, walang job na nakikita bago ang row nito.
        EncodeScaling::CONNECTION => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => 'encode',
            'retry_after' => EncodeScaling::RETRY_AFTER,
            'block_for' => max(0, (int) env('REDIS_QUEUE_BLOCK_FOR', 5)) ?: null,
            'after_commit' => true,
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

    // Ang loop ng chatbot:ai-pool at botcake:send-pool (TicketPool): ilang ms ang tulog kada ikot kapag walang ginagawa (idle)
    // at kapag may hawak o bagong kuha (busy). Ang idle na ikot ay ang claim query lang.
    'pools' => [
        'idle_ms' => (int) env('CHATBOT_POOL_IDLE_MS', 200),
        'busy_ms' => (int) env('CHATBOT_POOL_BUSY_MS', 5),
        // Ang pinakamatagal na oras ng isang sweep ng ticket (ang MAX_EXECUTION_TIME ng mga SELECT nito, SweepLimit).
        'sweep_ms' => (int) env('CHATBOT_SWEEP_MS', 10000),
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
