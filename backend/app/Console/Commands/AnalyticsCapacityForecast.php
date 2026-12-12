<?php

namespace App\Console\Commands;

use App\Services\Analytics\CapacityForecast;
use Illuminate\Console\Command;

class AnalyticsCapacityForecast extends Command
{
    protected $signature = 'analytics:capacity-forecast';

    protected $description = 'Forecast each person\'s workload against available hours for the coming weeks';

    public function handle(CapacityForecast $forecast): int
    {
        $this->info('Stored '.$forecast->refresh().' person-week row(s).');

        return self::SUCCESS;
    }
}
