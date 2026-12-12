<?php

namespace App\Console\Commands;

use App\Models\ComplianceItem;
use App\Models\Firm;
use App\Services\ComplianceSyncService;
use App\Support\FirmContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncComplianceItems extends Command
{
    protected $signature = 'compliance:sync {--firm= : Firm ID to synchronize} {--dry-run : Classify and count, then undo everything}';
    protected $description = 'Synchronize compliance items from live project, docket, and renewal deadlines';

    public function handle(ComplianceSyncService $service, FirmContext $context): int
    {
        $firms = Firm::active()
            ->when($this->option('firm'), fn ($query, $id) => $query->whereKey($id))
            ->get();

        if ($firms->isEmpty()) {
            $this->error('No active firm matched the requested scope.');
            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        foreach ($firms as $firm) {
            $counts = $context->run($firm, function () use ($service, $dry) {
                if ($dry) {
                    DB::beginTransaction();
                }
                $counts = $service->sync();
                if ($dry) {
                    $by = ComplianceItem::query()->where('status', '!=', 'Resolved')->selectRaw('verification, count(*) as c')->groupBy('verification')->pluck('c', 'verification');
                    foreach ($by as $level => $n) {
                        $this->line("  {$level}: {$n}");
                    }
                    DB::rollBack();
                }

                return $counts;
            });
            $this->info("{$firm->name}: {$counts['created']} created, {$counts['updated']} updated, {$counts['resolved']} resolved; {$counts['total']} active".($dry ? ' (dry run, nothing saved)' : '.'));
        }

        return self::SUCCESS;
    }
}
