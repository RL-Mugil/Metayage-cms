<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\DocketDeadline;
use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Built-in deadlines that come from the Indian Patents Act (accumulated renewal fees, Form 27, S.25 opposition, review petition,
 * appeal to the High Court) were generated on cases at other offices. Open ones are marked Waived with a note and audit-logged.
 * Deadlines whose applicability is a legal call (publication, request for examination, India national phase) are left for staff.
 */
class WaiveForeignIndianDeadlines extends Command
{
    protected $signature = 'patents:waive-foreign-indian-deadlines {--dry-run : Report only}';
    protected $description = 'Waive open Indian-only built-in deadlines generated on non-Indian cases';

    private const TITLES = ['Accumulated Renewal Fees Due', 'First Form 27 Statement of Working Due', 'Post-Grant Opposition Window Closes', 'Review Petition Due', 'Appeal to High Court Due'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $rows = DocketDeadline::withoutGlobalScopes()->where('status', 'Open')->where('source_type', 'Built-in Rule')->whereIn('title', self::TITLES)->whereNotNull('project_id')->get();
        $projects = Project::withoutGlobalScopes()->whereIn('id', $rows->pluck('project_id')->unique())->get()->keyBy('id');
        $total = 0;
        foreach ($rows->groupBy('project_id') as $pid => $group) {
            $p = $projects[$pid] ?? null;
            $office = strtoupper((string) ($p?->patent_office_code));
            if (! $p || $office === '' || $office === 'IN') {
                continue;
            }
            $this->line(sprintf('%s (%s): %s%s', $p->docket_number, $office, $group->pluck('title')->implode('; '), $dry ? ' (dry run)' : ''));
            $total += $group->count();
            if ($dry) {
                continue;
            }
            DB::transaction(function () use ($group, $p, $office) {
                foreach ($group as $d) {
                    $d->update(['status' => 'Waived', 'notes' => trim(($d->notes ? $d->notes."\n" : '')."Waived: an Indian-only rule generated on a {$office} case.")]);
                }
                AuditLog::create(['user_id' => null, 'action' => 'update', 'subject_type' => 'Project', 'subject_id' => $p->id,
                    'metadata' => ['source' => 'patents:waive-foreign-indian-deadlines', 'docket' => $p->docket_number, 'waived' => $group->pluck('id')->all()],
                    'ip_address' => null, 'user_agent' => 'artisan']);
            });
        }
        $this->info(sprintf('%d deadline(s) %s', $total, $dry ? 'would be waived (dry run, nothing written)' : 'waived'));

        return self::SUCCESS;
    }
}
