<?php

namespace App\Console\Commands;

use App\Services\OperationalMonitor;
use Illuminate\Console\Command;

final class RecordMonitoringHeartbeat extends Command
{
    protected $signature = 'siges:monitor-heartbeat';

    protected $description = 'Record the scheduler heartbeat used by operational monitoring';

    public function handle(OperationalMonitor $monitor): int
    {
        $monitor->recordSchedulerHeartbeat();

        return self::SUCCESS;
    }
}
