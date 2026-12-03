<?php

namespace App\Console\Commands;

use App\Models\PatentApplication;
use App\Models\RenewalSchedule;
use App\Support\DocketRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the per-office annuity calendar (config/renewal_calendars.php) current for every application filed at a configured office,
 * granted or still pending, so annuities that fall due before grant are tracked too. EP is handled by epo:sync (it needs the EPO Register
 * to know when the fees stop). Never changes a row that is Paid, Waived or invoiced.
 */
class SyncRenewalCalendars extends Command
{
    protected $signature = 'renewals:sync-calendars {--dry-run : Count only}';
    protected $description = 'Create missing annuity rows for applications at offices with a configured renewal calendar';

    public function handle(): int
    {
        $offices = array_values(array_diff(array_keys(config('renewal_calendars')), ['EP']));
        $dry = (bool) $this->option('dry-run');
        $rows = DB::table('projects as p')->join('patent_applications as a', 'a.id', '=', 'p.patent_application_id')
            ->whereIn('p.patent_office_code', $offices)->whereNull('p.deleted_at')->where('p.project_type', 'like', '%Patent%')
            ->whereNotNull('a.filing_date')->select('a.id', 'p.patent_office_code as office')->distinct()->get();
        $before = RenewalSchedule::withoutGlobalScopes()->count();
        $apps = 0;
        foreach ($rows as $r) {
            $app = PatentApplication::withoutGlobalScopes()->find($r->id);
            if (! $app) {
                continue;
            }
            $apps++;
            if ($dry) {
                continue;
            }
            DocketRules::generateCalendarRenewals($app, $r->office);
        }
        $this->info(sprintf('%d application(s) at %s checked; %d renewal row(s) created%s', $apps, implode('/', $offices), RenewalSchedule::withoutGlobalScopes()->count() - $before, $dry ? ' (dry run: none written)' : ''));

        return self::SUCCESS;
    }
}
