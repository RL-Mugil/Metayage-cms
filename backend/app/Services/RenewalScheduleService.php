<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RegisterPayment;
use App\Models\RenewalDecision;
use App\Models\RenewalSchedule;
use App\Models\User;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every staff change to a single renewal fee row: set / unlock its due date, record its payment, undo it,
 * record the client's instruction. One place, so the case Deadlines tab, the Renewals list, the dashboard
 * and Pending Payments always agree, and each change is audit-logged inside the same transaction.
 */
class RenewalScheduleService
{
    /** Set the due date by hand. The row is locked: auto-calculation keeps its hands off it. */
    public function setDueDate(RenewalSchedule $row, Carbon $date, string $reason, User $user, ?string $ip = null, ?string $agent = null): RenewalSchedule
    {
        return DB::transaction(function () use ($row, $date, $reason, $user, $ip, $agent) {
            $row = RenewalSchedule::lockForUpdate()->findOrFail($row->id);
            if ($row->status !== 'Unpaid') {
                throw ValidationException::withMessages(['due_date' => 'Only an unpaid renewal can be re-dated. Undo the payment first.']);
            }
            $before = $row->due_date?->toDateString();
            $values = ['due_date' => $date->toDateString(), 'due_date_locked' => true, 'due_date_source' => 'manual',
                'computed_due_date' => $row->computed_due_date ?? $row->due_date];
            // Window and grace follow the new date, keeping the row's own offsets.
            if ($row->grace_ends_on && $row->due_date) {
                $values['grace_ends_on'] = $date->copy()->addDays((int) $row->due_date->diffInDays($row->grace_ends_on, false));
            }
            if ($row->window_opens_on && $row->due_date) {
                $values['window_opens_on'] = $date->copy()->subDays((int) $row->window_opens_on->diffInDays($row->due_date, false));
            }
            $row->update($values);
            $this->audit($row, 'renewal_due_date_set', $user, $ip, $agent, ['from' => $before, 'to' => $date->toDateString(), 'reason' => $reason]);
            $this->touch();

            return $row->fresh();
        });
    }

    /** Hand the date back to the rules: restores the calculated due date. */
    public function unlock(RenewalSchedule $row, User $user, ?string $ip = null, ?string $agent = null): RenewalSchedule
    {
        return DB::transaction(function () use ($row, $user, $ip, $agent) {
            $row = RenewalSchedule::lockForUpdate()->findOrFail($row->id);
            $before = $row->due_date?->toDateString();
            $restored = $row->computed_due_date ?? $row->due_date;
            $values = ['due_date_locked' => false, 'due_date_source' => 'computed', 'due_date' => $restored];
            if ($row->grace_ends_on && $row->due_date && $restored) {
                $values['grace_ends_on'] = Carbon::parse($restored)->addDays((int) $row->due_date->diffInDays($row->grace_ends_on, false));
            }
            $row->update($values);
            $this->audit($row, 'renewal_due_date_unlocked', $user, $ip, $agent, ['from' => $before, 'to' => $restored?->toDateString()]);
            $this->touch();

            return $row->fresh();
        });
    }

    /**
     * Record that this one year was paid to the office: its payment details, the linked invoice, the docket
     * event, the renewal stages and the audit entry, all in one transaction.
     *
     * @param  array{paid_date: string, amount?: float|null, currency?: string|null, govt_fee?: float|null, professional_fee?: float|null, reference?: string|null, notes?: string|null}  $data
     */
    public function markPaid(RenewalSchedule $row, array $data, User $user, ?string $ip = null, ?string $agent = null): RenewalSchedule
    {
        return DB::transaction(function () use ($row, $data, $user, $ip, $agent) {
            $row = RenewalSchedule::with('application.projects')->lockForUpdate()->findOrFail($row->id);
            if (in_array($row->status, ['Paid', 'Waived'], true)) {
                throw ValidationException::withMessages(['status' => 'This renewal is already '.strtolower($row->status).'.']);
            }
            $paidDate = Carbon::parse($data['paid_date']);
            $app = $row->application;
            $project = $this->engagement($app);

            $row->update([
                'status' => 'Paid', 'paid_at' => $paidDate,
                'paid_amount' => $data['amount'] ?? null, 'paid_currency' => $data['currency'] ?? null,
                'paid_govt_fee' => $data['govt_fee'] ?? null, 'paid_professional_fee' => $data['professional_fee'] ?? null,
                'payment_reference' => $data['reference'] ?? null, 'payment_notes' => $data['notes'] ?? null, 'paid_by_id' => $user->id,
            ]);

            // Settle the linked quote / invoice the same way a confirmed receipt does.
            $invoice = $row->invoice()->lockForUpdate()->first();
            if ($invoice && $invoice->payment_status !== 'Confirmed' && ! $invoice->isFromZoho()) {
                $invoice->update(['payment_status' => 'Confirmed', 'payment_confirmed_at' => $paidDate]);
                $rate = (float) ($invoice->exchange_rate ?? 1) ?: 1.0;
                $amount = (float) ($invoice->balance_due ?? $invoice->invoice_amount);
                if ($invoice->type === 'invoice' && $amount > 0) {
                    RegisterPayment::create(['patent_invoice_in_id' => $invoice->id, 'client_id' => $invoice->client_id, 'source' => 'portal',
                        'recorded_by_id' => $user->id, 'zoho_payment_id' => 'portal:'.\Illuminate\Support\Str::uuid(), 'payment_date' => $paidDate->toDateString(),
                        'amount' => round($amount, 2), 'currency' => $invoice->currency ?: 'INR', 'exchange_rate' => $rate, 'amount_bcy' => round($amount * $rate, 2),
                        'payment_mode' => 'Bank transfer', 'reference' => $data['reference'] ?? 'Renewal payment recorded', 'estimated' => false, 'kind' => 'cash']);
                    $invoice->update(['balance_due' => 0]);
                }
                ClientLedgerSync::queue((int) $invoice->client_id);
            }

            $event = null;
            if ($project && $app) {
                $event = DocketRules::recordEvent('renewal_fee_paid', $paidDate, $project->id, $app->id,
                    $data['notes'] ?? ($row->display_label.' paid'), $user->id);
                if (! $row->isUsMaintenance() && $project->isRenewal()) {
                    app(RenewalPaymentService::class)->advanceStagesTo($project, (int) $row->renewal_year, $paidDate);
                }
            }

            $this->audit($row, 'renewal_year_paid', $user, $ip, $agent, [
                'paid_date' => $paidDate->toDateString(), 'amount' => $data['amount'] ?? null, 'reference' => $data['reference'] ?? null,
                'docket_event_id' => $event?->id, 'invoice_id' => $invoice?->id,
            ]);
            $this->touch();

            return $row->fresh(['invoice', 'decision']);
        });
    }

    /** Undo a payment recorded in error. The invoice, if any, is left alone and flagged for finance in the audit entry. */
    public function markUnpaid(RenewalSchedule $row, string $reason, User $user, ?string $ip = null, ?string $agent = null): RenewalSchedule
    {
        return DB::transaction(function () use ($row, $reason, $user, $ip, $agent) {
            $row = RenewalSchedule::with('application.projects')->lockForUpdate()->findOrFail($row->id);
            if ($row->status !== 'Paid') {
                throw ValidationException::withMessages(['status' => 'Only a paid renewal can be set back to unpaid.']);
            }
            $before = ['paid_at' => $row->paid_at?->toDateString(), 'amount' => $row->paid_amount, 'reference' => $row->payment_reference];
            $row->update(['status' => 'Unpaid', 'paid_at' => null, 'paid_amount' => null, 'paid_currency' => null, 'paid_govt_fee' => null,
                'paid_professional_fee' => null, 'payment_reference' => null, 'payment_notes' => null, 'paid_by_id' => null]);

            $project = $this->engagement($row->application);
            if ($project && $project->isRenewal() && ! $row->isUsMaintenance()) {
                $lastPaid = (int) RenewalSchedule::where('patent_application_id', $row->patent_application_id)->where('status', 'Paid')->max('renewal_year');
                app(RenewalPaymentService::class)->advanceStagesTo($project, $lastPaid ?: 1, Carbon::today());
            }
            $this->audit($row, 'renewal_year_unpaid', $user, $ip, $agent, ['reason' => $reason, 'was' => $before, 'invoice_id' => $row->patent_invoice_in_id]);
            $this->touch();

            return $row->fresh();
        });
    }

    /** The client's (or staff-recorded) instruction: renew / let it lapse / ask first. */
    public function recordDecision(RenewalSchedule $row, string $decision, ?string $note, User $user, ?string $ip = null, ?string $agent = null): RenewalDecision
    {
        return DB::transaction(function () use ($row, $decision, $note, $user, $ip, $agent) {
            $clientId = $row->application?->client_id;
            $record = RenewalDecision::updateOrCreate(
                ['renewal_schedule_id' => $row->id],
                ['client_id' => $clientId, 'decision' => $decision, 'note' => $note, 'decided_by_id' => $user->id]
            );
            $this->audit($row, 'renewal_decision_recorded', $user, $ip, $agent, ['decision' => $decision, 'note' => $note]);
            $this->touch();

            return $record;
        });
    }

    private function engagement(?PatentApplication $app): ?Project
    {
        if (! $app) {
            return null;
        }
        $projects = $app->relationLoaded('projects') ? $app->projects : $app->projects()->get();

        return $projects->first(fn (Project $p) => $p->isRenewal() || strtoupper((string) $p->service_code) === 'MFE') ?? $projects->first();
    }

    private function audit(RenewalSchedule $row, string $action, User $user, ?string $ip, ?string $agent, array $metadata): void
    {
        $project = $this->engagement($row->application);
        AuditLog::create([
            'user_id' => $user->id, 'action' => $action,
            'subject_type' => $project ? 'Project' : 'RenewalSchedule', 'subject_id' => $project?->id ?? $row->id,
            'metadata' => $metadata + ['renewal_schedule_id' => $row->id, 'renewal_year' => $row->renewal_year],
            'ip_address' => $ip, 'user_agent' => $agent,
        ]);
    }

    /** The dashboard metrics are cached for 5 minutes: every renewal change drops that cache. */
    private function touch(): void
    {
        Cache::increment('dashboard_v');
    }
}
