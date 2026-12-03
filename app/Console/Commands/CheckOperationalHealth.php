<?php

namespace App\Console\Commands;

use App\Services\OperationalMonitor;
use Illuminate\Console\Command;

final class CheckOperationalHealth extends Command
{
    protected $signature = 'siges:monitor {--json : Emit machine-readable JSON} {--no-alert : Do not emit logs or email alerts}';

    protected $description = 'Inspect SIGES uptime, errors, queues, scheduler and host capacity';

    public function handle(OperationalMonitor $monitor): int
    {
        $report = $monitor->inspect();

        if (! $this->option('no-alert')) {
            $monitor->alert($report);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($report['checks'] as $id => $check) {
                $this->line(($check['ok'] ? 'OK   ' : 'FAIL ').$id.' — '.$check['message']);
            }
        }

        return $report['status'] === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
