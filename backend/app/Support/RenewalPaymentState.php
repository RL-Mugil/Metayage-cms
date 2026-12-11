<?php

namespace App\Support;

use App\Models\RenewalSchedule;

/**
 * Where a renewal fee stands between "nothing raised" and "paid to the office". Derived from the row, its
 * linked quote / invoice and the client's instruction, so every screen (case, Renewals list, dashboard,
 * Pending Payments) reads the same answer.
 */
class RenewalPaymentState
{
    public const LABELS = [
        'not_raised'       => 'Not raised',
        'quote_sent'       => 'Quote sent',
        'client_approved'  => 'Client approved',
        'invoiced'         => 'Invoice raised',
        'payment_received' => 'Client paid · fee not yet filed',
        'paid'             => 'Paid to office',
        'waived'           => 'Waived',
        'lapse'            => 'Client: let lapse',
        'lapsed'           => 'Lapsed',
    ];

    /** States where the client still owes us an answer or money (counted apart from "overdue"). */
    public const AWAITING_CLIENT = ['quote_sent', 'invoiced'];

    public static function for(RenewalSchedule $row): string
    {
        if ($row->status === 'Paid') {
            return 'paid';
        }
        if ($row->status === 'Waived') {
            return 'waived';
        }
        if ($row->status === 'Lapsed') {
            return 'lapsed';
        }
        $invoice = $row->relationLoaded('invoice') ? $row->invoice : $row->invoice()->first();
        if ($invoice) {
            if ($invoice->payment_status === 'Confirmed' || ($invoice->type === 'invoice' && $invoice->balance_due !== null && (float) $invoice->balance_due <= 0)) {
                return 'payment_received';
            }
            if ($invoice->type === 'invoice') {
                return 'invoiced';
            }
            if ($invoice->type === 'quote' && ! in_array($invoice->status, ['Draft', 'Cancelled'], true)) {
                return 'quote_sent';
            }
        }
        $decision = $row->relationLoaded('decision') ? $row->decision : $row->decision()->first();
        if ($decision?->decision === 'lapse') {
            return 'lapse';
        }
        if ($decision?->decision === 'renew') {
            return 'client_approved';
        }

        return 'not_raised';
    }

    public static function label(string $state): string
    {
        return self::LABELS[$state] ?? $state;
    }
}
