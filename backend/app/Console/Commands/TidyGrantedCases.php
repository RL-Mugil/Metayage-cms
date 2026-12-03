<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\DocketDeadline;
use App\Models\Project;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * After a case's grant date is corrected from the public record (patents:apply-grant-records), clear what the old placeholder
 * date left behind: auto-filled stage dates that fall after the real grant (unknown, to be back-logged, the stage log's own
 * convention) and third-party windows (post-grant opposition / review) that simply elapsed, marked Waived with a note.
 * Renewal fees and Form 27 are real obligations and are never touched.
 */
class TidyGrantedCases extends Command
{
    protected $signature = 'patents:tidy-granted-cases {--dry-run : Report only}';
    protected $description = 'Clear placeholder stage dates and elapsed third-party windows on cases with a corrected grant date';

    /** Indian-only grant deadlines that were generated on foreign cases by mistake. */
    private const INDIA_ONLY = ['Accumulated Renewal Fees Due', 'First Form 27 Statement of Working Due'];

    private const WINDOWS = ['Post-grant review window closes (third parties)', 'Post-Grant Opposition Window Closes'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $dockets = [];
        foreach (glob(database_path('grant-records/*.json')) ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true) ?: [] as $r) {
                $dockets[$r['docket']] = $r['grant_date'];
            }
        }
        $stages = $windows = 0;
        foreach ($dockets as $docket => $grantDate) {
            $project = Project::where('docket_number', $docket)->first();
            $app = $project?->patentApplication;
            if (! $app || $app->grant_date?->toDateString() !== $grantDate) {
                continue; // grant date not applied to this case, so nothing here is provably wrong
            }
            $ss = $project->stages()->get()->filter(fn ($s) => ($s->actual_end_at && $s->end_source !== 'manual' && $s->actual_end_at->toDateString() > $grantDate)
                || ($s->actual_start_at && $s->start_source !== 'manual' && $s->actual_start_at->toDateString() > $grantDate));
            $ws = DocketDeadline::where('project_id', $project->id)->where('status', 'Open')->whereDate('due_date', '<', now())->whereIn('title', strtoupper((string) $project->patent_office_code) === 'IN' ? self::WINDOWS : array_merge(self::WINDOWS, self::INDIA_ONLY))->get();
            if ($ss->isEmpty() && $ws->isEmpty()) {
                continue;
            }
            $this->line(sprintf('%s: %d stage date(s) cleared, %d elapsed window(s) waived%s', $docket, $ss->count(), $ws->count(), $dry ? ' (dry run)' : ''));
            $stages += $ss->count();
            $windows += $ws->count();
            if ($dry) {
                continue;
            }
            DB::transaction(function () use ($project, $ss, $ws, $grantDate) {
                foreach ($ss as $s) {
                    $c = [];
                    if ($s->actual_end_at && $s->end_source !== 'manual' && $s->actual_end_at->toDateString() > $grantDate) {
                        $c += ['actual_end_at' => null, 'end_source' => null];
                    }
                    if ($s->actual_start_at && $s->start_source !== 'manual' && $s->actual_start_at->toDateString() > $grantDate) {
                        $c += ['actual_start_at' => null, 'start_source' => null];
                    }
                    $s->update($c);
                }
                foreach ($ws as $d) {
                    $d->update(['status' => 'Waived', 'notes' => trim(($d->notes ? $d->notes."\n" : '').'Waived: not applicable (third-party window already elapsed, or an Indian-only rule generated on a '.$project->patent_office_code.' case). Closed after the grant date was corrected from the public record.')]);
                }
                AuditLog::create(['user_id' => null, 'action' => 'update', 'subject_type' => 'Project', 'subject_id' => $project->id,
                    'metadata' => ['source' => 'patents:tidy-granted-cases', 'docket' => $project->docket_number, 'stage_dates_cleared' => $ss->pluck('stage_name')->all(), 'windows_waived' => $ws->pluck('id')->all()],
                    'ip_address' => null, 'user_agent' => 'artisan']);
            });
        }
        $this->info(sprintf('%d stage date(s) cleared, %d window(s) waived%s', $stages, $windows, $dry ? ' (dry run, nothing written)' : ''));

        return self::SUCCESS;
    }
}
