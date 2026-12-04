<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\DocketDeadline;
use App\Models\DocketEvent;
use App\Models\Project;
use App\Models\RenewalSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Undoes what the first DocketTrak reconcile got wrong: renewal rows marked Paid on the strength of matching year numbers
 * only (the portal's calendars count from the national filing date, DocketTrak's from the international one), and
 * deadlines that a divisional record put on its parent. Dry run by default: prints what it would change.
 */
class RepairDocketTrakImport extends Command
{
    protected $signature = 'dockettrak:repair {--apply : Change the data (default is a dry run)}';

    protected $description = 'Revert wrongly marked renewal payments and misplaced deadlines from the DocketTrak import';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLYING' : 'DRY RUN (nothing is changed)');
        $changes = 0;

        $audits = AuditLog::where('action', 'record_renewal_payment')->orderBy('id')->get()
            ->filter(fn ($a) => ($a->metadata['calendar'] ?? false) === true && ($a->metadata['rows_marked'] ?? 0) > 0);
        foreach ($audits as $audit) {
            $meta = $audit->metadata;
            $event = DocketEvent::find($meta['docket_event_id'] ?? 0);
            if (! $event || ! str_contains((string) $event->notes, 'From DocketTrak PTO status')) {
                continue;
            }
            $rows = RenewalSchedule::where('patent_application_id', $meta['application_id'])->where('status', 'Paid')
                ->where('renewal_year', '<=', $meta['paid_through_year'])->whereDate('paid_at', $meta['paid_date'])->get();
            $docket = Project::find($audit->subject_id)?->docket_number;
            foreach ($rows as $row) {
                $this->line("  {$docket}: renewal year {$row->renewal_year} (due {$row->due_date->toDateString()}) Paid on {$meta['paid_date']} -> Unpaid");
                $changes++;
                if ($apply) {
                    $row->update(['status' => 'Unpaid', 'paid_at' => null]);
                }
            }
            $this->line("  {$docket}: docket event #{$event->id} \"{$event->notes}\" deleted");
            if ($apply) {
                AuditLog::create(['action' => 'dockettrak_repair', 'subject_type' => 'Project', 'subject_id' => $audit->subject_id,
                    'metadata' => ['reverted_rows' => $rows->pluck('id'), 'deleted_event_id' => $event->id, 'paid_through_year' => $meta['paid_through_year']]]);
                $event->delete();
            }
        }

        $wrong = DocketDeadline::where('notes', 'like', 'Added from the DocketTrak export%')->where('title', 'like', 'Request examination for a divisional%')
            ->with('project')->get()->filter(fn ($d) => $d->project && strtoupper((string) $d->project->service_code) !== 'DIV' && ! str_ends_with(strtoupper((string) $d->project->docket_number), 'DIV'));
        foreach ($wrong as $d) {
            $this->line("  {$d->project->docket_number}: deadline \"{$d->title}\" {$d->due_date->toDateString()} belongs to a divisional case -> deleted");
            $changes++;
            if ($apply) {
                DB::transaction(function () use ($d) {
                    AuditLog::create(['action' => 'dockettrak_repair', 'subject_type' => 'Project', 'subject_id' => $d->project_id, 'metadata' => ['deleted_deadline' => $d->only(['id', 'title', 'due_date'])]]);
                    $d->delete();
                });
            }
        }

        $this->info($changes.' change(s)'.($apply ? ' made.' : ' would be made. Run with --apply after taking a backup.'));

        return self::SUCCESS;
    }
}
