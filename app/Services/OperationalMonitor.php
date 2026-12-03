<?php

namespace App\Services;

use App\Notifications\OperationalAlert;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class OperationalMonitor
{
    private const HEARTBEAT_KEY = 'siges:monitor:scheduler-heartbeat';

    private const ALERT_STATUS_KEY = 'siges:monitor:alert-status';

    private const ALERT_SENT_AT_KEY = 'siges:monitor:alert-sent-at';

    public function recordSchedulerHeartbeat(): void
    {
        $this->cache()->forever(self::HEARTBEAT_KEY, now()->timestamp);
    }

    public function recordApplicationError(): void
    {
        try {
            $cache = $this->cache();
            $key = $this->errorBucketKey(now());
            $minutes = max(1, (int) config('monitoring.error_window_minutes', 5));

            $cache->add($key, 0, now()->addMinutes($minutes + 2));
            $cache->increment($key);
        } catch (Throwable) {
            // Error tracking must never replace or hide the original exception report.
        }
    }

    /**
     * @return array{
     *   status: 'ok'|'critical',
     *   checked_at: string,
     *   checks: array<string, array{ok: bool, message: string}>,
     *   metrics: array<string, int|float|null>
     * }
     */
    public function inspect(): array
    {
        $checks = [];
        $metrics = [];

        $this->inspectUptime($checks);
        $this->inspectDatabase($checks);
        $this->inspectQueues($checks, $metrics);
        $this->inspectScheduler($checks, $metrics);
        $this->inspectErrors($checks, $metrics);
        $this->inspectDisk($checks, $metrics);
        $this->inspectMemory($checks, $metrics);
        $this->inspectLoad($checks, $metrics);

        return [
            'status' => collect($checks)->every(fn (array $check): bool => $check['ok']) ? 'ok' : 'critical',
            'checked_at' => now()->toIso8601String(),
            'checks' => $checks,
            'metrics' => $metrics,
        ];
    }

    /**
     * Log every failure and optionally send a rate-limited, synchronous email.
     *
     * @param  array{status: string, checks: array<string, array{ok: bool, message: string}>}  $report
     */
    public function alert(array $report): void
    {
        $failures = collect($report['checks'])
            ->filter(fn (array $check): bool => ! $check['ok'])
            ->map(fn (array $check, string $id): array => ['id' => $id, 'message' => $check['message']])
            ->values()
            ->all();

        $cache = $this->cache();
        $previous = (string) $cache->get(self::ALERT_STATUS_KEY, 'unknown');

        if ($report['status'] === 'ok') {
            $cache->forever(self::ALERT_STATUS_KEY, 'ok');

            if ($previous === 'critical') {
                Log::notice('SIGES operational monitoring recovered.');
                $this->sendEmail('recovered');
            }

            return;
        }

        Log::critical('SIGES operational monitoring detected failures.', [
            'failed_checks' => array_column($failures, 'id'),
            'operational_monitor_alert' => true,
        ]);

        $lastSentAt = (int) $cache->get(self::ALERT_SENT_AT_KEY, 0);
        $cooldown = max(1, (int) config('monitoring.alert_cooldown_minutes', 30)) * 60;
        $shouldSend = $previous !== 'critical' || now()->timestamp - $lastSentAt >= $cooldown;

        $cache->forever(self::ALERT_STATUS_KEY, 'critical');

        if ($shouldSend && $this->sendEmail('critical', $failures)) {
            $cache->forever(self::ALERT_SENT_AT_KEY, now()->timestamp);
        }
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     */
    private function inspectUptime(array &$checks): void
    {
        try {
            $response = Http::acceptJson()
                ->timeout(max(1, (int) config('monitoring.health_timeout_seconds', 10)))
                ->get((string) config('monitoring.health_url'));
            $ok = $response->successful();
            $checks['uptime'] = [
                'ok' => $ok,
                'message' => $ok ? 'Health endpoint is reachable.' : "Health endpoint returned HTTP {$response->status()}.",
            ];
        } catch (Throwable) {
            $checks['uptime'] = ['ok' => false, 'message' => 'Health endpoint is unreachable.'];
        }
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     */
    private function inspectDatabase(array &$checks): void
    {
        try {
            DB::select('SELECT 1');
            $checks['database'] = ['ok' => true, 'message' => 'Database is reachable.'];
        } catch (Throwable) {
            $checks['database'] = ['ok' => false, 'message' => 'Database is unreachable.'];
        }
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     * @param  array<string, int|float|null>  $metrics
     */
    private function inspectQueues(array &$checks, array &$metrics): void
    {
        $queues = config('monitoring.queues', []);
        $maxJobs = max(0, (int) config('monitoring.queue_max_jobs', 100));
        $maxAge = max(1, (int) config('monitoring.queue_max_age_seconds', 300));
        $largestQueue = 0;
        $oldestAge = 0;

        try {
            foreach ($queues as $queue) {
                $size = Queue::connection()->size($queue);
                $metrics["queue_{$queue}_jobs"] = $size;
                $largestQueue = max($largestQueue, $size);
            }

            $checks['queue_backlog'] = [
                'ok' => $largestQueue <= $maxJobs,
                'message' => $largestQueue <= $maxJobs
                    ? 'Queue backlog is within the configured limit.'
                    : "A queue has {$largestQueue} jobs; limit is {$maxJobs}.",
            ];
        } catch (Throwable) {
            $checks['queue_backlog'] = ['ok' => false, 'message' => 'Queue backlog could not be inspected.'];
        }

        try {
            if (config('queue.default') === 'database') {
                $connectionName = config('queue.connections.database.connection');
                $table = (string) config('queue.connections.database.table', 'jobs');
                $createdAt = DB::connection($connectionName)
                    ->table($table)
                    ->whereIn('queue', $queues)
                    ->min('created_at');
                $oldestAge = $createdAt === null ? 0 : max(0, now()->timestamp - (int) $createdAt);
            }

            $metrics['oldest_job_age_seconds'] = $oldestAge;
            $checks['job_age'] = [
                'ok' => $oldestAge <= $maxAge,
                'message' => $oldestAge <= $maxAge
                    ? 'Queued jobs are within the configured age limit.'
                    : "Oldest queued job is {$oldestAge} seconds old; limit is {$maxAge}.",
            ];
        } catch (Throwable) {
            $metrics['oldest_job_age_seconds'] = null;
            $checks['job_age'] = ['ok' => false, 'message' => 'Queued job age could not be inspected.'];
        }

        try {
            $failedConnection = config('queue.failed.database');
            $failedTable = (string) config('queue.failed.table', 'failed_jobs');
            $failed = DB::connection($failedConnection)->table($failedTable)->count();
            $maxFailed = max(0, (int) config('monitoring.failed_jobs_max', 0));
            $metrics['failed_jobs'] = $failed;
            $checks['failed_jobs'] = [
                'ok' => $failed <= $maxFailed,
                'message' => $failed <= $maxFailed
                    ? 'Failed jobs are within the configured limit.'
                    : "There are {$failed} failed jobs; limit is {$maxFailed}.",
            ];
        } catch (Throwable) {
            $metrics['failed_jobs'] = null;
            $checks['failed_jobs'] = ['ok' => false, 'message' => 'Failed jobs could not be inspected.'];
        }
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     * @param  array<string, int|float|null>  $metrics
     */
    private function inspectScheduler(array &$checks, array &$metrics): void
    {
        try {
            $heartbeat = $this->cache()->get(self::HEARTBEAT_KEY);
            $age = is_numeric($heartbeat) ? max(0, now()->timestamp - (int) $heartbeat) : null;
            $maxAge = max(1, (int) config('monitoring.scheduler_max_age_seconds', 300));
            $ok = $age !== null && $age <= $maxAge;
            $metrics['scheduler_heartbeat_age_seconds'] = $age;
            $checks['scheduler'] = [
                'ok' => $ok,
                'message' => $ok
                    ? 'Scheduler heartbeat is current.'
                    : ($age === null ? 'Scheduler heartbeat is missing.' : "Scheduler heartbeat is {$age} seconds old; limit is {$maxAge}."),
            ];
        } catch (Throwable) {
            $metrics['scheduler_heartbeat_age_seconds'] = null;
            $checks['scheduler'] = ['ok' => false, 'message' => 'Scheduler heartbeat could not be inspected.'];
        }
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     * @param  array<string, int|float|null>  $metrics
     */
    private function inspectErrors(array &$checks, array &$metrics): void
    {
        try {
            $minutes = max(1, (int) config('monitoring.error_window_minutes', 5));
            $errors = 0;

            for ($offset = 0; $offset < $minutes; $offset++) {
                $errors += (int) $this->cache()->get($this->errorBucketKey(now()->subMinutes($offset)), 0);
            }

            $maxErrors = max(0, (int) config('monitoring.error_max_count', 0));
            $metrics['application_errors_in_window'] = $errors;
            $checks['application_errors'] = [
                'ok' => $errors <= $maxErrors,
                'message' => $errors <= $maxErrors
                    ? 'Application errors are within the configured limit.'
                    : "There are {$errors} reported errors in {$minutes} minutes; limit is {$maxErrors}.",
            ];
        } catch (Throwable) {
            $metrics['application_errors_in_window'] = null;
            $checks['application_errors'] = ['ok' => false, 'message' => 'Application error counters could not be inspected.'];
        }
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     * @param  array<string, int|float|null>  $metrics
     */
    private function inspectDisk(array &$checks, array &$metrics): void
    {
        $path = (string) config('monitoring.disk_path', storage_path());
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        if (! is_float($free) || ! is_float($total) || $total <= 0) {
            $metrics['disk_free_bytes'] = null;
            $metrics['disk_free_percent'] = null;
            $checks['disk_space'] = ['ok' => false, 'message' => 'Disk capacity could not be inspected.'];

            return;
        }

        $percent = round(($free / $total) * 100, 2);
        $minBytes = max(0, (int) config('monitoring.disk_min_free_bytes', 1_073_741_824));
        $minPercent = max(0, (float) config('monitoring.disk_min_free_percent', 15));
        $ok = $free >= $minBytes && $percent >= $minPercent;
        $metrics['disk_free_bytes'] = (int) $free;
        $metrics['disk_free_percent'] = $percent;
        $checks['disk_space'] = [
            'ok' => $ok,
            'message' => $ok
                ? 'Disk capacity is within the configured limits.'
                : 'Available disk capacity is below the configured limit.',
        ];
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     * @param  array<string, int|float|null>  $metrics
     */
    private function inspectMemory(array &$checks, array &$metrics): void
    {
        $contents = @file_get_contents('/proc/meminfo');

        if (! is_string($contents)
            || preg_match('/^MemTotal:\s+(\d+)\s+kB$/m', $contents, $totalMatch) !== 1
            || preg_match('/^MemAvailable:\s+(\d+)\s+kB$/m', $contents, $availableMatch) !== 1
            || (int) $totalMatch[1] <= 0) {
            $metrics['memory_available_percent'] = null;
            $checks['memory_capacity'] = ['ok' => false, 'message' => 'Memory capacity could not be inspected.'];

            return;
        }

        $percent = round(((int) $availableMatch[1] / (int) $totalMatch[1]) * 100, 2);
        $minimum = max(0, (float) config('monitoring.memory_min_available_percent', 10));
        $metrics['memory_available_percent'] = $percent;
        $checks['memory_capacity'] = [
            'ok' => $percent >= $minimum,
            'message' => $percent >= $minimum
                ? 'Available memory is within the configured limit.'
                : 'Available memory is below the configured limit.',
        ];
    }

    /**
     * @param  array<string, array{ok: bool, message: string}>  $checks
     * @param  array<string, int|float|null>  $metrics
     */
    private function inspectLoad(array &$checks, array &$metrics): void
    {
        $load = sys_getloadavg();
        $cpuInfo = @file_get_contents('/proc/cpuinfo');
        $cpus = is_string($cpuInfo) ? preg_match_all('/^processor\s*:/m', $cpuInfo) : 0;

        if (! is_array($load) || ! isset($load[0]) || ! is_int($cpus) || $cpus < 1) {
            $metrics['load_per_cpu'] = null;
            $checks['load_capacity'] = ['ok' => false, 'message' => 'System load could not be inspected.'];

            return;
        }

        $perCpu = round((float) $load[0] / $cpus, 2);
        $maximum = max(0.1, (float) config('monitoring.load_max_per_cpu', 2));
        $metrics['load_per_cpu'] = $perCpu;
        $checks['load_capacity'] = [
            'ok' => $perCpu <= $maximum,
            'message' => $perCpu <= $maximum
                ? 'System load is within the configured limit.'
                : 'System load is above the configured limit.',
        ];
    }

    private function cache(): Repository
    {
        return Cache::store((string) config('monitoring.cache_store', 'file'));
    }

    private function errorBucketKey(Carbon $time): string
    {
        return 'siges:monitor:errors:'.$time->format('YmdHi');
    }

    /**
     * @param  list<array{id: string, message: string}>  $failures
     */
    private function sendEmail(string $status, array $failures = []): bool
    {
        $email = config('monitoring.alert_email');

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            Notification::route('mail', $email)->notifyNow(new OperationalAlert($status, $failures));

            return true;
        } catch (Throwable) {
            Log::error('SIGES operational alert email could not be delivered.');

            return false;
        }
    }
}
