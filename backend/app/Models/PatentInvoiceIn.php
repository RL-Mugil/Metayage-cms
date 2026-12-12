<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatentInvoiceIn extends Model
{
    protected $table = 'patent_invoices_in';

    protected $fillable = [
        'type', 'status', 'project_id', 'client_id', 'created_by_id',
        'docket_number', 'invoice_uin',
        'invoice_date', 'tax_invoice_date', 'tax_serial_number',
        'client_code_prefix', 'invention_number', 'patent_office_code',
        'first_inventor_name', 'invention_title', 'service_code',
        'client_name', 'client_reference', 'state_of_supply',
        'entity_status', 'patent_office_application_number',
        'additional_information', 'patent_office_acknowledgement',
        'remarks', 'uin_old', 'uin_old_2',
        'patent_office_fees', 'service_fees', 'discount_percentage', 'discount_amount', 'other_expenses',
        'igst_amount', 'cgst_amount', 'sgst_amount',
        'invoice_amount', 'attorney_fees', 'consultant_fees',
        'referral_fees', 'net_revenue', 'currency',
        // Renewal approve -> invoice -> proof -> confirm tracking (RenewalActionController)
        'payment_status', 'proof_document_id', 'status_note', 'status_note_by_id', 'status_note_at', 'promised_on', 'promise_note',
        'payment_confirmed_at',
        // Imported from Zoho Books (ZohoRegisterImporter): the register is the single source of truth.
        'source', 'zoho_invoice_id', 'zoho_number', 'zoho_status', 'converted_invoice_id', 'due_date',
        'exchange_rate', 'total_bcy', 'balance_due', 'amount_split_pending',
        // Export of services (USD) under LUT: frozen rate, forex charge line, LUT and SAC
        'supply_type', 'rate_date', 'rate_source', 'rate_overridden', 'rate_override_reason', 'forex_charge_pct', 'forex_charge_amount',
        'lut_number', 'lut_date', 'place_of_supply', 'sac_code',
        'import_hash',
        // InvoiceTrakUSD form fields
        'entered_by_id', 'client_manager_id', 'circle', 'payment_terms', 'payment_days', 'service_code_2', 'service_code_3',
        'settlement', 'waived_amount', 'waiver_requested_amount', 'waiver_requested_by_id', 'waiver_requested_at', 'waiver_reason', 'settled_by_id', 'settled_at', 'zoho_writeback', 'zoho_writeback_error',
    ];

    /** Fields Zoho owns on an imported row; the portal keeps its internal fields (fees, notes). */
    public const ZOHO_OWNED = [
        'type', 'status', 'invoice_date', 'due_date', 'tax_invoice_date', 'invoice_uin', 'docket_number',
        'patent_office_fees', 'service_fees', 'other_expenses', 'discount_amount', 'discount_percentage',
        'igst_amount', 'cgst_amount', 'sgst_amount', 'invoice_amount', 'currency', 'exchange_rate',
        'total_bcy', 'balance_due', 'payment_status', 'zoho_status', 'zoho_number',
    ];

    protected $casts = [
        'rate_date'           => 'date:Y-m-d',
        'lut_date'            => 'date:Y-m-d',
        'rate_overridden'     => 'boolean',
        'forex_charge_amount' => 'decimal:2',
        'settled_at'          => 'datetime',
        'waiver_requested_at' => 'datetime',
        'waiver_requested_amount' => 'decimal:2',
        'waived_amount'       => 'decimal:2',
        'invoice_date'        => 'date:Y-m-d',
        'tax_invoice_date'    => 'date:Y-m-d',
        'patent_office_fees'  => 'decimal:2',
        'service_fees'        => 'decimal:2',
        'discount_percentage' => 'decimal:2',
        'discount_amount'     => 'decimal:2',
        'other_expenses'      => 'decimal:2',
        'igst_amount'         => 'decimal:2',
        'cgst_amount'         => 'decimal:2',
        'sgst_amount'         => 'decimal:2',
        'invoice_amount'      => 'decimal:2',
        'attorney_fees'       => 'decimal:2',
        'consultant_fees'     => 'decimal:2',
        'referral_fees'       => 'decimal:2',
        'net_revenue'         => 'decimal:2',
        'status_note_at'      => 'datetime',
        'promised_on'         => 'date:Y-m-d',
        'payment_confirmed_at' => 'datetime',
        'due_date'            => 'date:Y-m-d',
        'exchange_rate'       => 'decimal:6',
        'total_bcy'           => 'decimal:2',
        'balance_due'         => 'decimal:2',
        'amount_split_pending' => 'boolean',
    ];

    /** Cash received so far on this document (reversed payments excluded). */
    public function paidAmount(): float
    {
        return round((float) RegisterPayment::cash()->where('patent_invoice_in_id', $this->id)->sum('amount'), 2);
    }

    /**
     * Keep balance_due and payment_status in step with the total, the payments and any waiver. Foreign-currency (USD) portal
     * invoices carry no balance until they are issued, so it is set here when issued, after an edit, and after a payment is
     * reversed. Zoho records, drafts, cancelled and rejected documents are left alone (unless forced by a reversal).
     */
    public function refreshBalance(bool $force = false): void
    {
        if ($this->type !== 'invoice' || $this->isFromZoho() || in_array($this->status, ['Draft', 'Cancelled', 'Rejected'], true)) {
            return;
        }
        if (! $force && ($this->currency ?: 'INR') === 'INR') {
            return;
        }
        $paid = $this->paidAmount();
        $left = max(0.0, round((float) $this->invoice_amount - $paid - (float) $this->waived_amount, 2));
        $update = ['balance_due' => $left];
        if ((float) $this->waived_amount <= 0.009) {
            $update['payment_status'] = $left <= 0.009 && $paid > 0.009 ? 'Confirmed' : ($paid > 0.009 ? 'Partially Paid' : 'Pending');
            $update['settlement'] = $paid > 0.009 ? 'paid' : null;
        }
        $this->forceFill($update)->save();
    }

    public function isFromZoho(): bool
    {
        return $this->source === 'zoho';
    }

    public function zohoRecord(): BelongsTo
    {
        return $this->belongsTo(ZohoInvoice::class, 'zoho_invoice_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function enteredBy()
    {
        return $this->belongsTo(User::class, 'entered_by_id');
    }

    public function clientManager()
    {
        return $this->belongsTo(User::class, 'client_manager_id');
    }

    /** The due date a payment-terms choice gives: on sight and advance are due on the document date; a number of days adds to it. */
    public static function dueDateFor(?string $date, ?string $terms, $days): ?string
    {
        if (! $date) {
            return null;
        }
        $d = \Carbon\Carbon::parse($date);
        if ($days === null || $days === '' ) {
            $days = preg_match('/(\d+)\s*days?/i', (string) $terms, $m) ? (int) $m[1] : 0;
        }

        return $d->addDays((int) $days)->toDateString();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by_id');
    }

    public function waiverRequestedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'waiver_requested_by_id');
    }

    /**
     * Quotes still open: sent or accepted, and not yet turned into a tax invoice (in the portal,
     * through Zoho, or invoiced in Zoho). One definition for receivables, ledgers and reminders.
     */
    public function scopeOpenQuotes($query)
    {
        return $query->where('patent_invoices_in.type', 'quote')->whereIn('patent_invoices_in.status', ['Sent', 'Accepted'])
            ->whereNull('patent_invoices_in.converted_invoice_id')
            // Invoiced, declined, expired or voided in Zoho: no longer open.
            ->where(fn ($q) => $q->whereNull('patent_invoices_in.zoho_status')->orWhereRaw('LOWER(patent_invoices_in.zoho_status) NOT IN (?, ?, ?, ?)', ['invoiced', 'declined', 'expired', 'void']))
            ->whereNotIn('patent_invoices_in.id', \App\Models\ZohoQuoteExport::where('source_type', 'in')->whereNotNull('invoice_id')->select('source_id'))
            // Safety net when the quote was invoiced without the link being recorded: a live invoice whose number is
            // this quote's number plus a 3-digit or /n suffix, for at least the quote's amount, is that quote's invoice.
            // (Matching on the case docket alone proves nothing: one case has several services.)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM patent_invoices_in inv WHERE inv.type = \'invoice\' AND inv.status NOT IN (\'Draft\', \'Cancelled\')
                AND patent_invoices_in.invoice_uin IS NOT NULL AND patent_invoices_in.invoice_uin <> \'\'
                AND left(inv.invoice_uin, length(patent_invoices_in.invoice_uin)) = patent_invoices_in.invoice_uin
                AND substr(inv.invoice_uin, length(patent_invoices_in.invoice_uin) + 1) ~ \'^(/[0-9]+|[0-9]{3})$\'
                AND COALESCE(inv.total_bcy, inv.invoice_amount) + 1 >= COALESCE(patent_invoices_in.total_bcy, patent_invoices_in.invoice_amount))');
    }

    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RegisterPayment::class, 'patent_invoice_in_id');
    }

    public function proofDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'proof_document_id');
    }

    public function statusNoteBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_note_by_id');
    }

    public function renewalSchedules(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RenewalSchedule::class, 'patent_invoice_in_id');
    }
}
