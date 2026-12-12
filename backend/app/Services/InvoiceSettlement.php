<?php

namespace App\Services;

use App\Jobs\ZohoSettlementWriteback;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\PatentInvoiceIn;
use App\Models\RegisterPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settling a register invoice from the portal: Mark paid (finance / partner / super admin)
 * and Waive off (requested by finance / manager, applied only when a partner or super admin
 * approves). Every step is audited inside its transaction; the result is written back to
 * Zoho Books afterwards (ZohoSettlementWriteback) and the Zoho sync never undoes it.
 */
class InvoiceSettlement
{
    public const PAY_ROLES = ['super_admin', 'partner', 'finance'];

    public const WAIVE_REQUEST_ROLES = ['super_admin', 'partner', 'finance', 'manager'];

    public const WAIVE_APPROVE_ROLES = ['super_admin', 'partner'];

    /** Mark paid: finance roles and anyone on Settings → Financial access. */
    public static function canPay(User $user): bool
    {
        return in_array($user->role, self::PAY_ROLES, true) || \App\Support\DataAccess::onFinanceList($user);
    }

    /** Request a waiver: as mark paid (a Director or System Admin then approves). */
    public static function canRequestWaiver(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'partner', 'finance'], true) || \App\Support\DataAccess::onFinanceList($user);
    }

    public const MODES = ['Bank transfer', 'Wire (SWIFT)', 'UPI', 'Cheque', 'Cash', 'Card', 'Other'];

    public function __construct(private readonly ClientLedgerSync $ledger) {}

    /** Record a payment (full or part) against the invoice's balance. */
    public function markPaid(PatentInvoiceIn $invoice, float $amount, string $date, string $mode, ?string $reference, User $user, ?string $ip = null, ?string $agent = null, array $extra = []): RegisterPayment
    {
        abort_unless(self::canPay($user), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can mark invoices paid.');
        \App\Support\FinancePeriod::assertOpen($date);

        $payment = DB::transaction(function () use ($invoice, $amount, $date, $mode, $reference, $user, $ip, $agent, $extra) {
            $row = PatentInvoiceIn::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $this->assertOpenInvoice($row);
            $balance = (float) $row->balance_due;
            abort_if($amount <= 0, 422, 'Enter an amount above zero.');
            abort_if($amount - $balance > 0.009, 422, 'The amount is more than the balance due ('.number_format($balance, 2).').');

            // A USD receipt is valued at the rate the bank credited (when given): the gap to the invoice's own rate is the
            // exchange gain or loss, posted to the client ledger. Otherwise the invoice's frozen rate is used.
            $rate = (float) ($extra['receipt_rate'] ?? 0) ?: $this->documentRate($row);
            $payment = RegisterPayment::create([
                'patent_invoice_in_id' => $row->id, 'client_id' => $row->client_id, 'source' => 'portal', 'recorded_by_id' => $user->id,
                'zoho_payment_id' => 'portal:'.Str::uuid(), 'payment_date' => Carbon::parse($date)->toDateString(),
                'amount' => round($amount, 2), 'currency' => $row->currency ?: 'INR', 'exchange_rate' => $rate,
                'amount_bcy' => round($amount * $rate, 2), 'payment_mode' => $mode, 'reference' => $reference, 'estimated' => false,
                'firc_number' => $extra['firc_number'] ?? null, 'firc_date' => $extra['firc_date'] ?? null,
                'remittance_reference' => $extra['remittance_reference'] ?? null, 'bank_charges' => $extra['bank_charges'] ?? null,
            ]);
            $left = round($balance - $amount, 2);
            $row->update([
                'balance_due' => max(0, $left),
                'payment_status' => $left <= 0.009 ? 'Confirmed' : 'Partially Paid',
                'settlement' => 'paid', 'settled_by_id' => $user->id, 'settled_at' => now(),
                'zoho_writeback' => $row->zoho_invoice_id ? 'pending' : 'not_applicable', 'zoho_writeback_error' => null,
            ]);
            AuditLog::create(['user_id' => $user->id, 'action' => 'mark_paid', 'subject_type' => 'PatentInvoiceIn', 'subject_id' => $row->id,
                'metadata' => ['amount' => $amount, 'date' => $date, 'mode' => $mode, 'reference' => $reference, 'balance_left' => max(0, $left), 'payment_id' => $payment->id],
                'ip_address' => $ip, 'user_agent' => $agent]);

            return $payment;
        });

        $this->afterChange($invoice->fresh());
        if ($invoice->fresh()->zoho_writeback === 'pending') {
            ZohoSettlementWriteback::dispatch($invoice->id, 'payment', $payment->id)->afterCommit();
        }

        return $payment;
    }

    /** Record a verified gateway payment. The gateway webhook is the trusted actor, not a user. */
    public function recordGatewayPayment(PatentInvoiceIn $invoice, float $amount, string $reference, string $gatewayPaymentId, ?string $ip = null): RegisterPayment
    {
        $payment = DB::transaction(function () use ($invoice, $amount, $reference, $gatewayPaymentId, $ip) {
            $row = PatentInvoiceIn::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $isQuote = $row->type === 'quote';
            if ($isQuote) {
                abort_unless(PatentInvoiceIn::openQuotes()->whereKey($row->id)->exists(), 422, 'This quotation is no longer available for payment.');
            } else {
                $this->assertOpenInvoice($row);
            }
            $existing = RegisterPayment::where('patent_invoice_in_id', $row->id)->where('zoho_payment_id', 'razorpay:'.$gatewayPaymentId)->first();
            if ($existing) return $existing;
            $quoteTotal = round((float) ($row->total_bcy ?? $row->invoice_amount), 2);
            $alreadyReceived = $isQuote
                ? (float) RegisterPayment::cash()->where('patent_invoice_in_id', $row->id)->sum('amount')
                : 0.0;
            $balance = $isQuote ? round(max(0, $quoteTotal - $alreadyReceived), 2) : (float) $row->balance_due;
            abort_if($amount <= 0 || $amount - $balance > 0.009, 422, 'Gateway amount does not match the balance due.');
            $rate = (float) ($row->exchange_rate ?? 1) ?: 1.0;
            $payment = RegisterPayment::create([
                'patent_invoice_in_id' => $row->id, 'client_id' => $row->client_id, 'source' => 'portal',
                'recorded_by_id' => null, 'zoho_payment_id' => 'razorpay:'.$gatewayPaymentId,
                'payment_date' => now()->toDateString(), 'amount' => round($amount, 2),
                'currency' => $row->currency ?: 'INR', 'exchange_rate' => $rate, 'amount_bcy' => round($amount * $rate, 2),
                'payment_mode' => 'Razorpay', 'reference' => $reference, 'estimated' => false, 'kind' => RegisterPayment::CASH,
            ]);
            $left = round(max(0, $balance - $amount), 2);
            $row->update($isQuote ? [
                'payment_status' => $left <= 0.009 ? 'Confirmed' : 'Partially Paid',
                'payment_confirmed_at' => $left <= 0.009 ? now() : null,
            ] : [
                'balance_due' => $left, 'payment_status' => $left <= 0.009 ? 'Confirmed' : 'Partially Paid',
                'settlement' => 'paid', 'settled_by_id' => null, 'settled_at' => now(),
                'zoho_writeback' => $row->zoho_invoice_id ? 'pending' : 'not_applicable', 'zoho_writeback_error' => null,
            ]);
            AuditLog::create(['user_id' => null, 'action' => 'razorpay_payment_captured', 'subject_type' => 'PatentInvoiceIn', 'subject_id' => $row->id,
                'metadata' => ['amount' => $amount, 'reference' => $reference, 'gateway_payment_id' => $gatewayPaymentId, 'payment_id' => $payment->id, 'document_type' => $row->type],
                'ip_address' => $ip, 'user_agent' => null]);
            return $payment;
        });
        $fresh = $invoice->fresh();
        $this->afterChange($fresh);
        if ($fresh?->type === 'invoice' && $fresh?->zoho_writeback === 'pending') ZohoSettlementWriteback::dispatch($fresh->id, 'payment', $payment->id)->afterCommit();
        $this->notifyGatewayPayment($fresh, $payment);
        return $payment;
    }

    /** Notify the client-facing team and finance recipients after a verified gateway capture. */
    private function notifyGatewayPayment(?PatentInvoiceIn $document, RegisterPayment $payment): void
    {
        if (! $document?->client_id) return;
        rescue(function () use ($document, $payment) {
            $client = $document->client;
            $ids = \App\Support\ClientTeam::staff($client)
                ->filter(fn ($u) => in_array($u->role, ['super_admin', 'partner', 'director', 'manager', 'finance'], true))
                ->pluck('id')->merge(\App\Support\DataAccess::financeAccessList())->unique()->values()->all();
            \App\Support\Notifier::push($ids, 'payment_received', 'Payment received',
                ($client->legal_name ?: $client->company_name ?: $client->client_code).' paid '.($document->currency ?: 'INR').' '.number_format((float) $payment->amount, 2).' via Razorpay for '.($document->invoice_uin ?: 'document '.$document->id).'.',
                '/payments-received', ['payment_id' => $payment->id, 'document_id' => $document->id, 'document_type' => $document->type]);
        }, null, true);
    }

    /** Void a test-mode Razorpay payment in the portal and rebuild the client ledger. */
    public function voidGatewayPayment(RegisterPayment $payment, User $user, ?string $ip = null, ?string $agent = null): void
    {
        abort_unless(in_array($user->role, ['super_admin', 'partner', 'director'], true), 403, 'Only a Director or System Admin can revoke a gateway test payment.');
        DB::transaction(function () use ($payment, $user, $ip, $agent) {
            $row = RegisterPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->source === 'portal' && str_starts_with((string) $row->zoho_payment_id, 'razorpay:'), 422, 'Only Razorpay portal payments can be revoked here.');
            abort_unless($row->voided_at === null, 422, 'This payment has already been revoked.');
            $document = PatentInvoiceIn::whereKey($row->patent_invoice_in_id)->lockForUpdate()->firstOrFail();
            $amount = (float) $row->amount;
            if ($document->type === 'invoice') {
                $original = round((float) ($document->total_bcy ?? $document->invoice_amount), 2);
                $newBalance = min($original, round((float) $document->balance_due + $amount, 2));
                $document->update([
                    'balance_due' => $newBalance,
                    'payment_status' => $newBalance <= 0.009 ? 'Confirmed' : ($newBalance < $original ? 'Partially Paid' : null),
                    'settlement' => $newBalance < $original ? 'paid' : null,
                    'settled_at' => $newBalance < $original ? $document->settled_at : null,
                    'settled_by_id' => $newBalance < $original ? $document->settled_by_id : null,
                    'zoho_writeback' => 'not_applicable',
                ]);
            } else {
                $remaining = (float) RegisterPayment::cash()->where('patent_invoice_in_id', $document->id)->where('id', '!=', $row->id)->sum('amount');
                $total = (float) ($document->total_bcy ?? $document->invoice_amount);
                $document->update([
                    'payment_status' => $remaining >= $total - 0.009 ? 'Confirmed' : ($remaining > 0.009 ? 'Partially Paid' : null),
                    'payment_confirmed_at' => $remaining >= $total - 0.009 ? $document->payment_confirmed_at : null,
                ]);
            }
            $row->update(['voided_at' => now(), 'voided_by_id' => $user->id, 'void_reason' => 'Razorpay test payment revoked']);
            AuditLog::create(['user_id' => $user->id, 'action' => 'razorpay_test_payment_revoked', 'subject_type' => 'RegisterPayment', 'subject_id' => $row->id,
                'metadata' => ['invoice_id' => $document->id, 'amount' => $amount, 'gateway_payment_id' => str_replace('razorpay:', '', (string) $row->zoho_payment_id)],
                'ip_address' => $ip, 'user_agent' => $agent]);
        });
        $this->afterChange($payment->invoice?->fresh());
    }

    /**
     * Reverse a payment that was recorded by mistake or bounced: it stays on record (voided, with who and why) but no longer
     * counts. The invoice balance and status are recomputed and the client ledger rebuilt. Same people as Mark paid.
     */
    /** The invoice's own rate; a USD row with none (an old import) takes the latest published rate, never 1. */
    private function documentRate($row): float
    {
        $own = (float) ($row->exchange_rate ?? 0);
        if ($own > 0 || strtoupper((string) $row->currency) === 'INR' || ! $row->currency) {
            return $own > 0 ? $own : 1.0;
        }

        return (float) (app(\App\Services\Fx\FxRateService::class)->at()['rate'] ?? 1.0) ?: 1.0;
    }

    public function reversePayment(RegisterPayment $payment, string $reason, User $user, ?string $ip = null, ?string $agent = null): void
    {
        abort_unless(self::canPay($user), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can reverse a payment.');
        abort_if(mb_strlen(trim($reason)) < 5, 422, 'Give a reason of at least 5 characters.');
        \App\Support\FinancePeriod::assertOpen($payment->payment_date);

        $invoiceId = DB::transaction(function () use ($payment, $reason, $user, $ip, $agent) {
            $row = RegisterPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->kind === RegisterPayment::CASH, 422, 'Only a cash payment can be reversed here.');
            abort_unless($row->voided_at === null, 422, 'This payment has already been reversed.');
            $document = PatentInvoiceIn::whereKey($row->patent_invoice_in_id)->lockForUpdate()->firstOrFail();
            abort_if($document->zoho_invoice_id, 422, 'This invoice is linked to Zoho Books: reverse the payment there and it follows here.');
            abort_unless($document->type === 'invoice', 422, 'Only an invoice payment can be reversed.');

            $row->update(['voided_at' => now(), 'voided_by_id' => $user->id, 'void_reason' => trim($reason)]);
            $document->refresh()->refreshBalance(true);
            AuditLog::create(['user_id' => $user->id, 'action' => 'payment_reversed', 'subject_type' => 'RegisterPayment', 'subject_id' => $row->id,
                'metadata' => ['invoice_id' => $document->id, 'uin' => $document->invoice_uin, 'amount' => (float) $row->amount, 'currency' => $row->currency, 'reason' => trim($reason), 'balance_after' => (float) $document->balance_due],
                'ip_address' => $ip, 'user_agent' => $agent]);

            return $document->id;
        });

        $this->afterChange(PatentInvoiceIn::find($invoiceId));
    }

    /** Ask for a waiver; partners and super admins are notified to approve it. */
    public function requestWaiver(PatentInvoiceIn $invoice, float $amount, string $reason, User $user, ?string $ip = null, ?string $agent = null): void
    {
        abort_unless(self::canRequestWaiver($user), 403, 'You cannot request a waiver.');
        \App\Support\FinancePeriod::assertOpen(now());   // the waiver is posted today
        DB::transaction(function () use ($invoice, $amount, $reason, $user, $ip, $agent) {
            $row = PatentInvoiceIn::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $this->assertOpenInvoice($row);
            abort_if($row->settlement === 'waiver_requested', 422, 'A waiver is already waiting for approval.');
            abort_if($amount <= 0 || $amount - (float) $row->balance_due > 0.009, 422, 'The waiver must be above zero and at most the balance due.');
            abort_if(trim($reason) === '', 422, 'Give a reason for the waiver.');
            $row->update(['settlement' => 'waiver_requested', 'waiver_requested_amount' => round($amount, 2), 'waiver_reason' => trim($reason),
                'waiver_requested_by_id' => $user->id, 'waiver_requested_at' => now()]);
            AuditLog::create(['user_id' => $user->id, 'action' => 'waiver_requested', 'subject_type' => 'PatentInvoiceIn', 'subject_id' => $row->id,
                'metadata' => ['amount' => $amount, 'reason' => $reason], 'ip_address' => $ip, 'user_agent' => $agent]);
            User::whereIn('role', self::WAIVE_APPROVE_ROLES)->where('status', 'Active')->where('id', '!=', $user->id)->pluck('id')
                ->pipe(fn ($ids) => \App\Support\Notifier::push($ids, 'waiver', 'Waiver approval needed',
                    "{$user->name} asks to waive ".($row->currency ?: 'INR').' '.number_format($amount, 2)." on {$row->invoice_uin}: {$reason}", '/pending-payments?waivers=1'));
        });
        $this->afterChange($invoice->fresh(), false);
    }

    /** Approve (applies the waiver and writes it off in Zoho) or reject a waiver request. */
    public function decideWaiver(PatentInvoiceIn $invoice, bool $approve, User $user, ?string $note = null, ?string $ip = null, ?string $agent = null): void
    {
        abort_unless(in_array($user->role, self::WAIVE_APPROVE_ROLES, true), 403, 'Only a partner or super admin can approve waivers.');
        if ($approve) {
            \App\Support\FinancePeriod::assertOpen(now());
        }
        $writeOff = false;
        DB::transaction(function () use ($invoice, $approve, $user, $note, $ip, $agent, &$writeOff) {
            $row = PatentInvoiceIn::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($row->settlement === 'waiver_requested', 422, 'There is no waiver waiting on this invoice.');
            abort_if($approve && $row->waiver_requested_by_id === $user->id && $user->role !== 'super_admin', 422, 'A waiver needs a second person to approve it.');
            $amount = (float) $row->waiver_requested_amount;
            if ($approve) {
                $left = round(max(0, (float) $row->balance_due - $amount), 2);
                $writeOff = $left <= 0.009 && (bool) $row->zoho_invoice_id;
                $row->update([
                    'waived_amount' => round((float) $row->waived_amount + $amount, 2), 'balance_due' => $left,
                    'payment_status' => $left <= 0.009 ? 'Waived' : 'Partially Paid', 'settlement' => $left <= 0.009 ? 'waived' : 'paid',
                    'settled_by_id' => $user->id, 'settled_at' => now(), 'waiver_requested_amount' => null,
                    'zoho_writeback' => $row->zoho_invoice_id ? ($writeOff ? 'pending' : 'failed') : 'not_applicable',
                    'zoho_writeback_error' => $row->zoho_invoice_id && ! $writeOff ? 'Zoho writes off whole balances only; record the part waiver in Zoho by hand (credit note).' : null,
                ]);
            } else {
                $row->update(['settlement' => (float) $row->waived_amount > 0 ? 'waived' : (str_contains((string) $row->payment_status, 'Paid') ? 'paid' : null),
                    'waiver_requested_amount' => null]);
            }
            AuditLog::create(['user_id' => $user->id, 'action' => $approve ? 'waiver_approved' : 'waiver_rejected', 'subject_type' => 'PatentInvoiceIn', 'subject_id' => $row->id,
                'metadata' => ['amount' => $amount, 'reason' => $row->waiver_reason, 'note' => $note], 'ip_address' => $ip, 'user_agent' => $agent]);
            if ($row->waiver_requested_by_id) {
                \App\Support\Notifier::push($row->waiver_requested_by_id, 'waiver', $approve ? 'Waiver approved' : 'Waiver rejected',
                    "{$user->name} ".($approve ? 'approved' : 'rejected')." the waiver on {$row->invoice_uin}".($note ? ": {$note}" : '.'), '/pending-payments');
            }
        });
        $this->afterChange($invoice->fresh());
        if ($writeOff) {
            ZohoSettlementWriteback::dispatch($invoice->id, 'writeoff')->afterCommit();
        }
    }

    private function assertOpenInvoice(PatentInvoiceIn $row): void
    {
        abort_unless($row->type === 'invoice' && ! in_array($row->status, ['Draft', 'Cancelled'], true), 422, 'Only issued invoices can be settled.');
        abort_if((float) $row->balance_due <= 0.009, 422, 'This invoice has nothing left to pay.');
    }

    /** Ledger and cached figures follow the settlement. */
    private function afterChange(?PatentInvoiceIn $row, bool $ledger = true): void
    {
        if ($ledger && $row?->client_id) {
            $this->ledger->sync($row->client_id);
        }
        Cache::increment('dashboard_v');
    }
}
