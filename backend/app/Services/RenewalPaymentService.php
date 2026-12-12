<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Models\User;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that renewal / maintenance fees were paid up to a given year: the docket event, the Paid rows,
 * the renewal-service stages and the audit entry. Used by the docket screen (DocketController::storeRenewalPaid)
 * and by the DocketTrak reconcile import, so both behave the same.
 */
class RenewalPaymentService
{
    /**
     * Standard renewals (India and offices without a fixed calendar): rows 3..N Paid, later years re-dated from the
     * payment anniversary, renewal engagement created on the first payment and its stages advanced.
     */
    public function record(Project $project, PatentApplication $app, int $paidThroughYear, Carbon $paidDate, ?string $notes, User $user, ?string $ip = null, ?string $agent = null): Project
    {
        return DB::transaction(function () use ($project, $app, $paidDate, $paidThroughYear, $notes, $user, $ip, $agent) {
            $target = $this->resolveRenewalTargetProject($project, $app, $user, $ip, $agent);

            $event = DocketRules::recordEvent(
                'renewal_fee_paid',
                $paidDate,
                $target->id,
                $app->id,
                $notes ?? "Renewal/maintenance fees paid through year {$paidThroughYear}",
                $user->id
            );

            // Mark every renewal year up to and including the paid one — creating the row
            // first if this is the very first payment recorded for the case. Never
            // downgrade an already Paid/Waived row.
            for ($year = 3; $year <= $paidThroughYear; $year++) {
                $row = RenewalSchedule::firstOrCreate(
                    ['patent_application_id' => $app->id, 'renewal_year' => $year],
                    ['due_date' => $paidDate, 'status' => 'Unpaid']
                );
                if (! in_array($row->status, ['Paid', 'Waived'], true)) {
                    $row->update(['status' => 'Paid', 'paid_at' => $paidDate]);
                }
            }

            // Anniversary-of-payment rule for every year still ahead — applied only
            // going forward from this real payment, and only to rows still Unpaid
            // (mirrors the guard already in DocketRules::generateRenewalSchedule()).
            for ($year = $paidThroughYear + 1; $year <= 20; $year++) {
                $due = $paidDate->copy()->addYears($year - $paidThroughYear);
                $row = RenewalSchedule::firstOrCreate(
                    ['patent_application_id' => $app->id, 'renewal_year' => $year],
                    ['due_date' => $due, 'status' => 'Unpaid']
                );
                $row->applyCalculated(['due_date' => $due]);
            }

            $this->advanceRenewalStages($target, $paidThroughYear, $paidDate);

            AuditLog::create([
                'user_id'      => $user->id,
                'action'       => 'record_renewal_payment',
                'subject_type' => 'Project',
                'subject_id'   => $target->id,
                'metadata'     => [
                    'source_project_id' => $project->id,
                    'application_id'    => $app->id,
                    'paid_through_year' => $paidThroughYear,
                    'paid_date'         => $paidDate->toDateString(),
                    'docket_event_id'   => $event->id,
                    'successor_created' => $target->id !== $project->id,
                ],
                'ip_address'   => $ip,
                'user_agent'   => $agent,
            ]);

            return $target;
        });
    }

    /**
     * Offices with a fixed renewal calendar (GB, AU, NZ, SG, CA, EP): the calendar rows up to the paid year are marked Paid
     * where they exist; later rows keep their calendar dates and no renewal engagement is created.
     */
    public function recordOnCalendar(Project $project, PatentApplication $app, int $paidThroughYear, Carbon $paidDate, ?string $notes, User $user, ?string $ip = null, ?string $agent = null): int
    {
        return DB::transaction(function () use ($project, $app, $paidThroughYear, $paidDate, $notes, $user, $ip, $agent) {
            $marked = 0;
            foreach (RenewalSchedule::where('patent_application_id', $app->id)->where('renewal_year', '<=', $paidThroughYear)->whereNotIn('status', ['Paid', 'Waived'])->get() as $row) {
                $row->update(['status' => 'Paid', 'paid_at' => $paidDate]);
                $marked++;
            }
            $event = DocketRules::recordEvent('renewal_fee_paid', $paidDate, $project->id, $app->id, $notes ?? "Renewal fees paid through year {$paidThroughYear}", $user->id);
            AuditLog::create([
                'user_id' => $user->id, 'action' => 'record_renewal_payment', 'subject_type' => 'Project', 'subject_id' => $project->id,
                'metadata' => ['application_id' => $app->id, 'paid_through_year' => $paidThroughYear, 'paid_date' => $paidDate->toDateString(),
                    'docket_event_id' => $event->id, 'rows_marked' => $marked, 'calendar' => true],
                'ip_address' => $ip, 'user_agent' => $agent,
            ]);

            return $marked;
        });
    }

    /**
     * US patents: maintenance fees at 3.5 / 7.5 / 11.5 years (renewal_year 4 / 8 / 12),
     * not annual renewals. Marks the paid fee and any earlier one Paid, on the case's MFE
     * (maintenance) engagement, created on the first payment like REN/RNF for India.
     */
    public function recordUsMaintenance(Project $project, PatentApplication $app, int $paidThroughYear, Carbon $paidDate, ?string $notes, User $user, ?string $ip = null, ?string $agent = null): Project
    {
        return DB::transaction(function () use ($project, $app, $paidThroughYear, $paidDate, $notes, $user, $ip, $agent) {
            $target = Project::where('patent_application_id', $app->id)->where('service_code', 'MFE')->first()
                ?? app(InventionFamilyService::class)->createBranch($project, [
                    'patent_office_code' => $project->patent_office_code,
                    'service_code'       => 'MFE',
                    'note'               => 'Auto-created on first maintenance fee payment',
                    'complete_source'    => true,
                ], $user, ['ip_address' => $ip, 'user_agent' => $agent]);

            $label = DocketRules::maintenanceLabel($paidThroughYear);
            $event = DocketRules::recordEvent('renewal_fee_paid', $paidDate, $target->id, $app->id, $notes ?? "{$label} paid", $user->id);

            $schedule = $app->grant_date ? DocketRules::usMaintenanceSchedule(Carbon::parse($app->grant_date)) : [];
            foreach ([4, 8, 12] as $year) {
                if ($year > $paidThroughYear) {
                    break;
                }
                $fee = collect($schedule)->firstWhere('renewal_year', $year);
                $row = RenewalSchedule::firstOrCreate(
                    ['patent_application_id' => $app->id, 'renewal_year' => $year],
                    ['due_date' => $fee['due'] ?? $paidDate, 'status' => 'Unpaid', 'label' => DocketRules::maintenanceLabel($year),
                        'window_opens_on' => $fee['window_opens'] ?? null, 'grace_ends_on' => $fee['grace_ends'] ?? null]
                );
                if (! in_array($row->status, ['Paid', 'Waived'], true)) {
                    $row->update(['status' => 'Paid', 'paid_at' => $paidDate]);
                }
            }

            AuditLog::create([
                'user_id'      => $user->id,
                'action'       => 'record_renewal_payment',
                'subject_type' => 'Project',
                'subject_id'   => $target->id,
                'metadata'     => [
                    'source_project_id' => $project->id, 'application_id' => $app->id,
                    'paid_through_year' => $paidThroughYear, 'maintenance_fee' => $label,
                    'paid_date' => $paidDate->toDateString(), 'docket_event_id' => $event->id,
                    'successor_created' => $target->id !== $project->id,
                ],
                'ip_address'   => $ip,
                'user_agent'   => $agent,
            ]);

            return $target;
        });
    }

    /**
     * Find the case's existing REN/RNF engagement, or auto-create one from whichever
     * engagement the payment was docketed against — not service-code-specific, since the
     * seeded service_transition_rules already cover every real path to grant (FER/SER/TER/
     * HRG -> RNF, each gated on application legal_status = Granted).
     */
    private function resolveRenewalTargetProject(Project $project, PatentApplication $app, User $user, ?string $ip, ?string $agent): Project
    {
        $existing = Project::where('patent_application_id', $app->id)
            ->whereIn('service_code', ['REN', 'RNF'])
            ->first();
        if ($existing) {
            return $existing;
        }

        return app(InventionFamilyService::class)->createBranch($project, [
            'patent_office_code' => $project->patent_office_code,
            'service_code'       => 'RNF',
            'note'               => 'Auto-created on first renewal fee payment',
            'complete_source'    => true,
        ], $user, ['ip_address' => $ip, 'user_agent' => $agent]);
    }

    /**
     * Advances the renewal ProjectStage rows to match a payment through $paidThroughYear —
     * stage sequence_order N corresponds to renewal year N+2 (0 = "Not renewed", per
     * DocketRules::renewalStageNames()). Every stage up to and including that year is
     * Completed with the real payment date; the next one (if any) becomes the active
     * "In Progress" stage, matching this app's existing stage-advancement convention.
     */
    public function advanceStagesTo(Project $target, int $paidThroughYear, Carbon $paidDate): void
    {
        $target->loadMissing('stages');
        $this->advanceRenewalStages($target, $paidThroughYear, $paidDate);
    }

    private function advanceRenewalStages(Project $target, int $paidThroughYear, Carbon $paidDate): void
    {
        $completedThroughIndex = $paidThroughYear - 2;
        foreach ($target->stages as $stage) {
            if ($stage->sequence_order <= $completedThroughIndex) {
                $stage->update([
                    'status'          => 'Completed',
                    'actual_start_at' => $stage->actual_start_at ?? $paidDate,
                    'actual_end_at'   => $paidDate,
                ]);
            } elseif ($stage->sequence_order === $completedThroughIndex + 1) {
                $stage->update(['status' => 'In Progress', 'actual_start_at' => $paidDate, 'actual_end_at' => null]);
            } elseif ($stage->status !== 'Pending') {
                $stage->update(['status' => 'Pending', 'actual_start_at' => null, 'actual_end_at' => null]);
            }
        }
    }
}
