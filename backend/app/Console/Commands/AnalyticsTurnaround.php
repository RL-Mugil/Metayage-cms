<?php

namespace App\Console\Commands;

use App\Services\Analytics\TurnaroundBenchmarks;
use Illuminate\Console\Command;

class AnalyticsTurnaround extends Command
{
    protected $signature = 'analytics:turnaround';

    protected $description = 'Recompute turnaround benchmarks per patent office, service and stage';

    public function handle(TurnaroundBenchmarks $benchmarks): int
    {
        $this->info('Stored '.$benchmarks->refresh().' benchmark row(s).');

        return self::SUCCESS;
    }
}
