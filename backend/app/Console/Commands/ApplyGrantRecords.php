<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Project;
use App\Support\DocketRules;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Correct a case's grant number and grant date from the public patent record (placeholder dates were logged
 * when the status was set to Granted). Goes through DocketRules::recordEvent so the docket deadlines that are
 * computed from the grant date are regenerated, and is audit-logged. Only rows in the record's office (default US) whose
 * application number matches the record are touched.
 */
class ApplyGrantRecords extends Command
{
    protected $signature = 'patents:apply-grant-records {--path= : JSON file (default: every file in database/grant-records)} {--dry-run : Report only}';
    protected $description = 'Set grant number and grant date on cases from verified public patent records';

    public function handle(): int
    {
        $files = $this->option('path') ? [$this->option('path')] : (glob(database_path('grant-records/*.json')) ?: []);
        $records = [];
        foreach ($files as $file) {
            $part = json_decode((string) @file_get_contents($file), true);
            if (! is_array($part)) {
                $this->error("Cannot read {$file}");

                return self::FAILURE;
            }
            $records = array_merge($records, $part);
        }
        $dry = (bool) $this->option('dry-run');
        $counts = ['updated' => 0, 'unchanged' => 0, 'skipped' => 0];

        foreach ($records as $r) {
            $project = Project::where('docket_number', $r['docket'] ?? '')->first();
            if (! $project) {
                $this->warn("{$r['docket']}: no such case, skipped");
                $counts['skipped']++;

                continue;
            }
            $app = $project->patentApplication;
            $office = strtoupper($r['office'] ?? 'US');
            if (strtoupper((string) $project->patent_office_code) !== $office || ! $app) {
                $this->warn("{$project->docket_number}: not a {$office} case with an application record, skipped");
                $counts['skipped']++;

                continue;
            }
            $norm = fn ($v) => preg_replace('/\D/', '', (string) $v);
            $portalNo = $norm($app->application_number ?: $project->application_number);
            if ($portalNo === '' || $portalNo !== $norm($r['application_number'] ?? '')) {
                $this->warn("{$project->docket_number}: application number differs (portal {$portalNo}), skipped");
                $counts['skipped']++;

                continue;
            }
            $date = Carbon::parse($r['grant_date']);
            $oldDate = $app->grant_date?->toDateString();
            $oldNo = $app->grant_number;
            if ($oldDate === $date->toDateString() && $oldNo === $r['grant_number']) {
                $counts['unchanged']++;

                continue;
            }
            $this->line(sprintf('%s: %s / %s -> %s / %s%s', $project->docket_number, $oldNo ?? 'no number', $oldDate ?? 'no date', $r['grant_number'], $date->toDateString(), $dry ? ' (dry run)' : ''));
            if (! $dry) {
                DB::transaction(function () use ($project, $app, $r, $date, $oldDate, $oldNo) {
                    $app->update(['grant_number' => $r['grant_number']]);
                    DocketRules::recordEvent('granted', $date, $project->id, $app->id, 'Corrected from the public patent record ('.$r['grant_number'].')', null);
                    AuditLog::create(['user_id' => null, 'action' => 'update', 'subject_type' => 'PatentApplication', 'subject_id' => $app->id,
                        'metadata' => ['source' => 'patents:apply-grant-records', 'docket' => $project->docket_number, 'grant_date' => [$oldDate, $date->toDateString()], 'grant_number' => [$oldNo, $r['grant_number']]],
                        'ip_address' => null, 'user_agent' => 'artisan']);
                });
            }
            $counts['updated']++;
        }
        $this->info(sprintf('%d updated, %d unchanged, %d skipped%s', $counts['updated'], $counts['unchanged'], $counts['skipped'], $dry ? ' (dry run, nothing written)' : ''));

        return self::SUCCESS;
    }
}
