<?php

namespace App\Console\Commands;

use App\Services\Analytics\ClientHealth;
use Illuminate\Console\Command;

class AnalyticsClientHealth extends Command
{
    protected $signature = 'analytics:client-health {--rollup-only : Only roll up portal logins}';

    protected $description = 'Roll up portal activity and recompute client health scores (staff only)';

    public function handle(ClientHealth $health): int
    {
        $this->info('Rolled up '.$health->rollupActivity().' activity row(s).');
        if (! $this->option('rollup-only')) {
            $this->info('Scored '.$health->refresh().' client(s).');
        }

        return self::SUCCESS;
    }
}
