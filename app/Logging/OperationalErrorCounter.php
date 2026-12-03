<?php

namespace App\Logging;

use App\Services\OperationalMonitor;
use Illuminate\Log\Logger;
use Monolog\Level;
use Monolog\LogRecord;

final class OperationalErrorCounter
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(function (LogRecord $record): LogRecord {
            if ($record->level->value >= Level::Error->value
                && ($record->context['operational_monitor_alert'] ?? false) !== true) {
                app(OperationalMonitor::class)->recordApplicationError();
            }

            return $record;
        });
    }
}
