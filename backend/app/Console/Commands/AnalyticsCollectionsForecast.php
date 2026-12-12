<?php

namespace App\Console\Commands;

use App\Services\Analytics\CollectionsForecast;
use Illuminate\Console\Command;

class AnalyticsCollectionsForecast extends Command
{
    protected $signature = 'analytics:collections-forecast';

    protected $description = 'Predict when each open invoice will be paid';

    public function handle(CollectionsForecast $forecast): int
    {
        $this->info('Forecast '.$forecast->refresh().' open invoice(s).');

        return self::SUCCESS;
    }
}
