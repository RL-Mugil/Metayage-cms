<?php

namespace App\Console\Commands;

use App\Models\PatentApplication;
use App\Support\DocketRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hard-deletes deadline and renewal rows that never applied (see docs/legal-rules-audit-2026-12-04.md) together with every trace
 * of them: the audit entries the waive commands wrote, and compliance items built from them. Run only after a verified backup.
 * Paid, invoiced or client-decided renewals are never touched.
 */
class PurgeNotApplicableDeadlines extends Command
{
    protected $signature = 'deadlines:purge-not-applicable {--dry-run : Count only}';
    protected $description = 'Delete not-applicable deadline and renewal rows and their traces';

    private const INFORMATIONAL = ['Publication Expected%', 'Publication expected%', 'Post-Grant Opposition Window Closes', 'Post-grant review window closes%'];
    private const INDIA_GRANT_ONLY = ['Accumulated Renewal Fees Due', 'First Form 27 Statement of Working Due'];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $this->line('Database: '.DB::connection()->getDatabaseName().($dry ? ' (dry run)' : ''));

        DB::beginTransaction();
        try {
            $ids = $this->deadlineIds();
            $this->line(sprintf('Deadlines: %d (Waived %d, informational open %d, Indian-only on non-patent cases %d)', count($ids['all']), count($ids['waived']), count($ids['informational']), count($ids['non_patent'])));

            $renewalIds = $this->renewalIds();
            $this->line(sprintf('Renewal rows on non-IN, non-US cases (Unpaid/Waived, not invoiced or decided): %d', count($renewalIds)));

            $audit = DB::table('audit_logs')->where('user_agent', 'artisan')
                ->whereRaw("(metadata::jsonb ->> 'source') in (?, ?)", ['patents:tidy-granted-cases', 'patents:waive-foreign-indian-deadlines']);
            $this->line('Audit entries written by the waive commands: '.(clone $audit)->count());

            $keys = array_merge(array_map(fn ($i) => "docket_deadline:{$i}", $ids['all']), array_map(fn ($i) => "renewal_schedule:{$i}", $renewalIds));
            $items = 0;
            foreach (array_chunk($keys, 1000) as $chunk) {
                $items += DB::table('compliance_items')->whereIn('source_key', $chunk)->count();
            }
            $this->line('Compliance items built from them: '.$items);

            if ($dry) {
                DB::rollBack();
                $this->info('Dry run: nothing deleted.');

                return self::SUCCESS;
            }

            foreach (array_chunk($keys, 1000) as $chunk) {
                DB::table('compliance_items')->whereIn('source_key', $chunk)->delete();
            }
            foreach (array_chunk($ids['all'], 1000) as $chunk) {
                DB::table('docket_deadlines')->whereIn('id', $chunk)->delete();
            }
            foreach (array_chunk($renewalIds, 1000) as $chunk) {
                DB::table('renewal_schedules')->whereIn('id', $chunk)->delete();
            }
            $auditDeleted = $audit->delete();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Regenerate each affected application's renewal rows from its own office calendar (offices not in config get none).
        $apps = DB::table('patent_applications as a')->join('projects as p', 'p.patent_application_id', '=', 'a.id')
            ->whereIn('p.patent_office_code', array_keys(config('renewal_calendars')))->whereNull('p.deleted_at')
            ->select('a.id', 'p.patent_office_code')->distinct()->get();
        $made = 0;
        foreach ($apps as $row) {
            $app = PatentApplication::withoutGlobalScopes()->find($row->id);
            if ($app) {
                DocketRules::generateCalendarRenewals($app, $row->patent_office_code);
                $made++;
            }
        }
        $this->info(sprintf('Deleted: %d deadlines, %d renewal rows, %d audit entries, %d compliance items. Renewal calendars regenerated for %d applications.',
            count($ids['all']), count($renewalIds), $auditDeleted, $items, $made));

        return self::SUCCESS;
    }

    /** @return array{all: int[], waived: int[], informational: int[], non_patent: int[]} */
    private function deadlineIds(): array
    {
        $waived = DB::table('docket_deadlines')->where('status', 'Waived')->pluck('id')->all();
        $info = DB::table('docket_deadlines')->where('status', 'Open')->where('source_type', 'Built-in Rule')
            ->where(function ($q) {
                foreach (self::INFORMATIONAL as $t) {
                    $q->orWhere('title', 'like', $t);
                }
            })->pluck('id')->all();
        $nonPatent = DB::table('docket_deadlines as d')->join('projects as p', 'p.id', '=', 'd.project_id')
            ->where('d.status', 'Open')->where('d.source_type', 'Built-in Rule')->whereIn('d.title', self::INDIA_GRANT_ONLY)
            ->where(fn ($q) => $q->whereNull('p.project_type')->orWhere('p.project_type', 'not like', '%Patent%'))->pluck('d.id')->all();

        return ['all' => array_values(array_unique(array_merge($waived, $info, $nonPatent))), 'waived' => $waived, 'informational' => $info, 'non_patent' => $nonPatent];
    }

    /** Old Indian-pattern rows on applications that only belong to cases at other offices. */
    private function renewalIds(): array
    {
        return DB::table('renewal_schedules as r')
            ->whereIn('r.status', ['Unpaid', 'Waived'])->whereNull('r.patent_invoice_in_id')->whereNull('r.label') // rows from an office calendar carry a label; the old Indian-pattern ones do not
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('renewal_decisions as d')->whereColumn('d.renewal_schedule_id', 'r.id'))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('projects as p')->whereColumn('p.patent_application_id', 'r.patent_application_id')
                ->whereNull('p.deleted_at')->whereNotNull('p.patent_office_code')->whereNotIn('p.patent_office_code', ['IN', 'US']))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('projects as p')->whereColumn('p.patent_application_id', 'r.patent_application_id')
                ->whereNull('p.deleted_at')->whereIn('p.patent_office_code', ['IN', 'US']))
            ->pluck('r.id')->all();
    }
}
