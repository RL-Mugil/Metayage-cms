<?php

namespace App\Console\Commands;

use App\Services\OpsServerMetrics;
use Illuminate\Console\Command;

class CollectOpsMetrics extends Command
{
    protected $signature = 'ops:collect-metrics';
    protected $description = 'Record a read-only server health snapshot for the Super Admin dashboard';

    public function handle(OpsServerMetrics $metrics): int
    {
        $snapshot = $metrics->record();
        $this->info($snapshot->health_ok ? 'Operations snapshot recorded.' : 'Operations snapshot recorded with attention items.');
        return self::SUCCESS;
    }
}
