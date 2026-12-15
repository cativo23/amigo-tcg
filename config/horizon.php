<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
        // 0 turns the check off: the nightly drain's jobs wait in place for
        // their tcgdex rate-limit slot, so this queue waits long by design.
        'redis:refresh' => 0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    // The framework's default 'recent_failed'/'failed' of 10080 (7 days)
    // lets a failed-job storm balloon Redis's own Horizon bookkeeping past
    // its container memory limit — in one such storm 25,831 of 27,708 keys
    // were this telemetry, unrelated to the actual queue backlog. 48h is
    // enough to investigate a real incident; the durable record is the
    // `failed_jobs` DB table and Bugsink, not this Redis-side copy.
    //
    // Recent and completed records (about 3 kB each, one per job run) are
    // kept for minutes: the nightly price sync runs tens of thousands of
    // jobs, and an hour of them is what Redis would hold when it ends.
    // 'recent' matches 'completed' because a completed job's record
    // expires with 'completed' and the recent list skips ids without one.
    'trim' => [
        'recent' => 15,
        'pending' => 60,
        'completed' => 15,
        'recent_failed' => 2880,
        'failed' => 2880,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            // Listed in PRIORITY order: every worker checks 'default'
            // (emails, alerts, ImportSetJob), then 'imports' (an import's
            // per-card SyncCardPricingJob, see App\Jobs\ImportSetJob),
            // then 'refresh' (the nightly catalog:refresh-prices drain).
            // The drain's jobs wait in place for their rate-limit slot, so
            // 'refresh' stays full all night: it is last so nothing else
            // waits behind it, and a set import pauses it while it runs.
            // This only holds with balancing OFF — under 'auto'/'simple'
            // Horizon builds one process pool PER queue, each floored at
            // minProcesses=1, which caps a busy queue at a single worker.
            // A single unbalanced pool keeps the order: every idle worker
            // takes from the first queue that has a job.
            'queue' => ['default', 'imports', 'refresh'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 48,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],

        // The daily tcgcsv pull (SyncTcgcsvPricesJob): one job that can
        // run for minutes, kept off the default pool so it never holds up
        // pricing syncs. Its own timeout and backoff live on the job.
        // WarmValueSeriesJob (hourly, one per public user) shares this one
        // worker, so warming the Activity charts adds no process to the
        // container; measured on the prod copy, one user's job peaks about
        // 20 MB above a booted worker.
        'supervisor-tcgcsv' => [
            'connection' => 'redis-long',
            'queue' => ['tcgcsv'],
            'balance' => 'off',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            // A tcgcsv run holds every group's prices and products and every
            // linked print at once, and PHP's allocator keeps freed memory, so
            // the worker ends each daily run above 64 MB and Horizon replaces
            // it once the job is done ("Worker STOPPED Memory limit
            // exceeded"). That restart is intended: a higher limit would keep
            // the run's high-water mark in the container all day. The run's
            // figures are in the 'tcgcsv sync' log (memory_peak_mb,
            // memory_end_mb).
            'memory' => 64,
            'tries' => 0,
            'timeout' => 600,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 2,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
