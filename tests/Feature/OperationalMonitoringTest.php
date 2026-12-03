<?php

namespace Tests\Feature;

use App\Notifications\OperationalAlert;
use App\Services\OperationalMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class OperationalMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'monitoring.cache_store' => 'array',
            'monitoring.health_url' => 'https://siges.test/up',
            'monitoring.health_timeout_seconds' => 1,
            'monitoring.queues' => ['default'],
            'monitoring.queue_max_jobs' => 10,
            'monitoring.queue_max_age_seconds' => 300,
            'monitoring.failed_jobs_max' => 0,
            'monitoring.scheduler_max_age_seconds' => 300,
            'monitoring.error_window_minutes' => 5,
            'monitoring.error_max_count' => 0,
            'monitoring.disk_min_free_bytes' => 0,
            'monitoring.disk_min_free_percent' => 0,
            'monitoring.memory_min_available_percent' => 0,
            'monitoring.load_max_per_cpu' => 1000,
            'monitoring.alert_email' => null,
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'sqlite',
            'queue.failed.database' => 'sqlite',
        ]);
    }

    public function test_healthy_monitor_covers_uptime_queues_scheduler_errors_and_capacity(): void
    {
        Http::fake(['https://siges.test/up' => Http::response('OK', 200)]);
        $monitor = app(OperationalMonitor::class);
        $monitor->recordSchedulerHeartbeat();

        $report = $monitor->inspect();

        $this->assertSame('ok', $report['status']);
        $this->assertSame([
            'uptime',
            'database',
            'queue_backlog',
            'job_age',
            'failed_jobs',
            'scheduler',
            'application_errors',
            'disk_space',
            'memory_capacity',
            'load_capacity',
        ], array_keys($report['checks']));
        $this->assertTrue(collect($report['checks'])->every(fn (array $check): bool => $check['ok']));
        $this->assertSame(0, $report['metrics']['queue_default_jobs']);
        $this->assertSame(0, $report['metrics']['failed_jobs']);
        $this->assertSame(0, $report['metrics']['application_errors_in_window']);
    }

    public function test_monitor_fails_for_unavailable_uptime_stale_jobs_failures_errors_and_missing_heartbeat(): void
    {
        Http::fake(['https://siges.test/up' => Http::response('unavailable', 503)]);
        config()->set([
            'monitoring.queue_max_jobs' => 1,
            'monitoring.queue_max_age_seconds' => 30,
        ]);
        DB::table('jobs')->insert([
            [
                'queue' => 'default',
                'payload' => '{"secret":"must-not-leak"}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => now()->subMinutes(10)->timestamp,
                'created_at' => now()->subMinutes(10)->timestamp,
            ],
            [
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => now()->timestamp,
                'created_at' => now()->timestamp,
            ],
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => '00000000-0000-4000-8000-000000000033',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{"token":"another-secret"}',
            'exception' => 'sensitive stack trace',
            'failed_at' => now(),
        ]);
        $monitor = app(OperationalMonitor::class);
        Log::error('Synthetic error with no production data.');

        $report = $monitor->inspect();
        $encoded = json_encode($report);

        $this->assertSame('critical', $report['status']);
        foreach (['uptime', 'queue_backlog', 'job_age', 'failed_jobs', 'scheduler', 'application_errors'] as $id) {
            $this->assertFalse($report['checks'][$id]['ok'], "Expected {$id} to fail.");
        }
        $this->assertStringNotContainsString('must-not-leak', $encoded);
        $this->assertStringNotContainsString('another-secret', $encoded);
        $this->assertStringNotContainsString('sensitive stack trace', $encoded);
    }

    public function test_monitor_command_returns_machine_readable_status_and_nonzero_on_failure(): void
    {
        Http::fake([
            'https://siges.test/up' => Http::sequence()
                ->push('OK', 200)
                ->push('down', 500),
        ]);
        app(OperationalMonitor::class)->recordSchedulerHeartbeat();

        $healthyExit = Artisan::call('siges:monitor', ['--json' => true, '--no-alert' => true]);
        $healthy = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $healthyExit);
        $this->assertSame('ok', $healthy['status']);

        $failedExit = Artisan::call('siges:monitor', ['--json' => true, '--no-alert' => true]);
        $failed = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $failedExit);
        $this->assertSame('critical', $failed['status']);
        $this->assertFalse($failed['checks']['uptime']['ok']);
    }

    public function test_email_alert_is_optional_rate_limited_and_reports_recovery(): void
    {
        Notification::fake();
        config()->set('monitoring.alert_email', 'operations@example.test');
        $monitor = app(OperationalMonitor::class);
        $critical = [
            'status' => 'critical',
            'checks' => [
                'uptime' => ['ok' => false, 'message' => 'Health endpoint is unreachable.'],
                'database' => ['ok' => true, 'message' => 'Database is reachable.'],
            ],
        ];

        $monitor->alert($critical);
        $monitor->alert($critical);

        Notification::assertSentOnDemandTimes(OperationalAlert::class, 1);
        Notification::assertSentOnDemand(OperationalAlert::class, function (OperationalAlert $alert, array $channels, object $notifiable): bool {
            return $alert->status === 'critical'
                && $alert->failures === [['id' => 'uptime', 'message' => 'Health endpoint is unreachable.']]
                && $notifiable->routes['mail'] === 'operations@example.test';
        });
        Http::fake(['https://siges.test/up' => Http::response('OK', 200)]);
        $monitor->recordSchedulerHeartbeat();
        $this->assertSame(0, $monitor->inspect()['metrics']['application_errors_in_window']);

        $monitor->alert([
            'status' => 'ok',
            'checks' => ['uptime' => ['ok' => true, 'message' => 'Health endpoint is reachable.']],
        ]);

        Notification::assertSentOnDemandTimes(OperationalAlert::class, 2);
        Notification::assertSentOnDemand(OperationalAlert::class, fn (OperationalAlert $alert): bool => $alert->status === 'recovered');
    }

    public function test_health_route_schedule_and_systemd_monitor_are_prepared(): void
    {
        $this->get('/up')->assertOk();

        Artisan::call('schedule:list');
        $this->assertStringContainsString('siges:monitor-heartbeat', Artisan::output());

        $service = file_get_contents(base_path('deploy/systemd/siges-monitor.service'));
        $timer = file_get_contents(base_path('deploy/systemd/siges-monitor.timer'));
        $environment = file_get_contents(base_path('deploy/production.env.example'));

        $this->assertIsString($service);
        $this->assertStringContainsString('artisan siges:monitor --json', $service);
        $this->assertStringContainsString('StandardOutput=journal', $service);
        $this->assertIsString($timer);
        $this->assertStringContainsString('OnUnitActiveSec=5min', $timer);
        $this->assertStringContainsString('Persistent=true', $timer);
        $this->assertIsString($environment);
        $this->assertMatchesRegularExpression('/^MONITOR_ALERT_EMAIL=$/m', $environment);
        $this->assertStringContainsString('MONITOR_CACHE_STORE=file', $environment);
    }
}
