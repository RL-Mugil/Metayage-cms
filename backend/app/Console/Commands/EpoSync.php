<?php

namespace App\Console\Commands;

use App\Services\Epo\EpoNotifier;
use App\Services\Epo\EpoOpsClient;
use App\Services\Epo\EpoSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EpoSync extends Command
{
    protected $signature = 'epo:sync {--application= : Only this application number} {--dry-run : Show what would be proposed} {--report : List the EPO Register status of every EP application}';
    protected $description = 'Look up EP applications at the EPO and queue grant/publication changes for staff approval';

    public function handle(): int
    {
        $client = new EpoOpsClient();
        if ($reason = $client->notReadyReason()) {
            $this->warn($reason);

            return self::SUCCESS; // a closed card or a fair-use wait is not an error
        }
        $dry = (bool) $this->option('dry-run');
        $stats = (new EpoSyncService($client))->run($dry, $this->option('application') ?: null);
        $summary = sprintf('EPO sync: %d checked, %d proposed, %d need a manual match%s%s', $stats['checked'], $stats['proposed'], $stats['unmatched'],
            $stats['stopped'] ? ' — stopped: '.$stats['stopped'] : '', $dry ? ' (dry run)' : '');
        if ($this->option('report')) {
            foreach ($stats['report'] as $line) {
                $this->line($line);
            }
        }
        $this->info($summary);
        if (! $dry) {
            EpoNotifier::duesSummary();
            DB::table('integration_logs')->insert(['slug' => 'epo_ops', 'event_type' => 'sync', 'status' => $stats['stopped'] ? 'fail' : 'ok',
                'summary' => mb_substr($summary, 0, 250), 'payload' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        return self::SUCCESS;
    }
}
