<?php

namespace App\Console\Commands;

use App\Services\ProductionReadiness;
use Illuminate\Console\Command;

class CheckProductionReadiness extends Command
{
    protected $signature = 'siges:production-check';

    protected $description = 'Check production configuration without changing records';

    public function handle(ProductionReadiness $readiness): int
    {
        $checks = $readiness->configurationChecks();

        try {
            $checks = [...$checks, ...$readiness->databaseChecks()];
        } catch (\Throwable) {
            $checks = [...$checks, ...[
                'Database reachable' => false,
                'Connected database account matches configuration' => false,
                'Database grants limited to application CRUD' => false,
                'No seeded default passwords' => false,
                'All stored secrets encrypted and readable' => false,
                'Strong WhatsApp webhook verify token' => false,
            ]];
        }

        foreach ($checks as $label => $passed) {
            $this->line(($passed ? 'OK   ' : 'FAIL ').$label);
        }
        $this->comment('Also verify DNS/TLS, services, off-server backups and integrations on the target host.');

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
