<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One renewal fee due on a granted patent. India: annual renewal for years 3-20.
 * US: maintenance fee at 3.5 / 7.5 / 11.5 years, stored as renewal_year 4 / 8 / 12
 * with a label and its payment window (see DocketRules::usMaintenanceSchedule()).
 */
class RenewalSchedule extends Model
{
    protected $fillable = [
        'patent_application_id', 'renewal_year', 'label', 'due_date', 'window_opens_on', 'grace_ends_on',
        'status', 'paid_at', 'patent_invoice_in_id',
        'due_date_locked', 'due_date_source', 'computed_due_date',
        'paid_amount', 'paid_currency', 'paid_govt_fee', 'paid_professional_fee', 'payment_reference', 'payment_notes', 'paid_by_id',
    ];

    protected $casts = [
        'due_date'        => 'date',
        'window_opens_on' => 'date',
        'grace_ends_on'   => 'date',
        'paid_at'         => 'date',
        'computed_due_date' => 'date',
        'due_date_locked' => 'boolean',
        'paid_amount'     => 'decimal:2',
        'paid_govt_fee'   => 'decimal:2',
        'paid_professional_fee' => 'decimal:2',
    ];

    protected $appends = ['display_label'];

    public function application()
    {
        return $this->belongsTo(PatentApplication::class, 'patent_application_id');
    }

    public function invoice()
    {
        return $this->belongsTo(PatentInvoiceIn::class, 'patent_invoice_in_id');
    }

    /** "Maintenance fee (3.5 years)" for a US row, else "Renewal year 5". */
    public function getDisplayLabelAttribute(): string
    {
        return $this->label ?: "Renewal year {$this->renewal_year}";
    }

    public function decision()
    {
        return $this->hasOne(RenewalDecision::class, 'renewal_schedule_id');
    }

    /**
     * Apply freshly calculated dates to an Unpaid row. A row whose due date was set by hand keeps it:
     * only the calculated date is remembered, so Unlock can restore it.
     *
     * @param  array<string, mixed>  $values  due_date plus any of label / window_opens_on / grace_ends_on
     */
    public function applyCalculated(array $values): void
    {
        if ($this->status !== 'Unpaid') {
            return;
        }
        $due = $values['due_date'];
        if ($this->due_date_locked) {
            $this->update(['computed_due_date' => $due]);

            return;
        }
        if (! $this->due_date || ! $this->due_date->isSameDay($due) || $this->computed_due_date === null) {
            $this->update($values + ['computed_due_date' => $due, 'due_date_source' => 'computed']);
        }
    }

    public function isUsMaintenance(): bool
    {
        return $this->label !== null && str_starts_with($this->label, 'Maintenance fee');
    }
}
