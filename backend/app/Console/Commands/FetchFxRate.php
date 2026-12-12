<?php

namespace App\Console\Commands;

use App\Services\Fx\FxRateService;
use Illuminate\Console\Command;

class FetchFxRate extends Command
{
    protected $signature = 'fx:fetch';

    protected $description = 'Fetch the daily USD to INR rate used by export (USD) quotes and invoices';

    public function handle(FxRateService $fx): int
    {
        try {
            $row = $fx->fetch();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            report($e);

            return self::FAILURE;
        }
        $this->info($row ? "Stored {$row->rate} for {$row->rate_date->toDateString()} ({$row->source})" : 'Already up to date.');

        return self::SUCCESS;
    }
}
