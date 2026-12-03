<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RazorpayOrder extends Model
{
    protected $fillable = ['patent_invoice_in_id', 'client_id', 'razorpay_order_id', 'razorpay_payment_id', 'amount', 'invoice_amount', 'fee_amount', 'currency', 'mode', 'status', 'signature', 'payload', 'paid_at'];
    protected $casts = ['amount' => 'decimal:2', 'invoice_amount' => 'decimal:2', 'fee_amount' => 'decimal:2', 'payload' => 'array', 'paid_at' => 'datetime'];
    public function invoice() { return $this->belongsTo(PatentInvoiceIn::class, 'patent_invoice_in_id'); }
}
