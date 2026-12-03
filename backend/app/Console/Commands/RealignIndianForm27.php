<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\DocketDeadline;
use App\Support\DocketRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Open First Form 27 deadlines on Indian cases were dated with a formula that ignored the 2024 transition (IP India FAQ
 * 26.08.2024: patents granted before FY 2023-24 start their first block with FY 2023-24, due 30.09.2026). Recomputes them
 * from the case's recorded grant date; completed and waived rows are not touched.
 */
class RealignIndianForm27 extends Command
{
    protected $signature = 'patents:realign-form27 {--dry-run : Report only}';
    protected $description = 'Recompute open Indian Form 27 deadlines under the 2024 transition rule';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $n = 0;
        $rows = DocketDeadline::withoutGlobalScopes()->with('project')->where('status', 'Open')->where('title', 'First Form 27 Statement of Working Due')
            ->where('source_type', 'Built-in Rule')->get();
        foreach ($rows as $d) {
            $project = $d->project;
            $app = $project?->patentApplication;
            if (! $project || strtoupper((string) $project->patent_office_code) !== 'IN' || ! str_contains((string) $project->project_type, 'Patent') || ! $app?->grant_date) {
                continue;
            }
            $due = DocketRules::firstForm27Due($app->grant_date);
            $outer = $due->copy()->setDate($due->year, 12, 31);
            if ($d->due_date?->isSameDay($due) && $d->extended_due_date?->isSameDay($outer)) {
                continue;
            }
            $this->line(sprintf('%s: %s -> %s (extended %s)%s', $project->docket_number, $d->due_date?->toDateString(), $due->toDateString(), $outer->toDateString(), $dry ? ' (dry run)' : ''));
            if (! $dry) {
                DB::transaction(function () use ($d, $due, $outer, $project) {
                    $old = $d->due_date?->toDateString();
                    $d->update(['due_date' => $due, 'statutory_due_date' => $due, 'extended_due_date' => $outer,
                        'legal_basis' => 'Patents (Amendment) Rules 2024 and IP India FAQ 26.08.2024 — one Form 27 per 3 financial years; 3 months more by Form 4 (Rule 131(2))']);
                    AuditLog::create(['user_id' => null, 'action' => 'update', 'subject_type' => 'DocketDeadline', 'subject_id' => $d->id,
                        'metadata' => ['source' => 'patents:realign-form27', 'docket' => $project->docket_number, 'due_date' => [$old, $due->toDateString()]],
                        'ip_address' => null, 'user_agent' => 'artisan']);
                });
            }
            $n++;
        }
        $this->info(sprintf('%d Form 27 deadline(s) %s', $n, $dry ? 'would change (dry run, nothing written)' : 'realigned'));

        return self::SUCCESS;
    }
}
