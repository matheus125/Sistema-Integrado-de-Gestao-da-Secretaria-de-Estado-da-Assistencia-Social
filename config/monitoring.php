<?php

return [
    'cache_store' => env('MONITOR_CACHE_STORE', 'file'),
    'health_url' => env('MONITOR_HEALTH_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/up'),
    'health_timeout_seconds' => (int) env('MONITOR_HEALTH_TIMEOUT_SECONDS', 10),

    'queues' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MONITOR_QUEUES', 'exports,notifications,default')),
    ))),
    'queue_max_jobs' => (int) env('MONITOR_QUEUE_MAX_JOBS', 100),
    'queue_max_age_seconds' => (int) env('MONITOR_QUEUE_MAX_AGE_SECONDS', 300),
    'failed_jobs_max' => (int) env('MONITOR_FAILED_JOBS_MAX', 0),

    'scheduler_max_age_seconds' => (int) env('MONITOR_SCHEDULER_MAX_AGE_SECONDS', 300),
    'error_window_minutes' => (int) env('MONITOR_ERROR_WINDOW_MINUTES', 5),
    'error_max_count' => (int) env('MONITOR_ERROR_MAX_COUNT', 0),

    'disk_path' => env('MONITOR_DISK_PATH', storage_path()),
    'disk_min_free_bytes' => (int) env('MONITOR_DISK_MIN_FREE_BYTES', 1_073_741_824),
    'disk_min_free_percent' => (float) env('MONITOR_DISK_MIN_FREE_PERCENT', 15),
    'memory_min_available_percent' => (float) env('MONITOR_MEMORY_MIN_AVAILABLE_PERCENT', 10),
    'load_max_per_cpu' => (float) env('MONITOR_LOAD_MAX_PER_CPU', 2),

    'alert_email' => env('MONITOR_ALERT_EMAIL'),
    'alert_cooldown_minutes' => (int) env('MONITOR_ALERT_COOLDOWN_MINUTES', 30),
];
