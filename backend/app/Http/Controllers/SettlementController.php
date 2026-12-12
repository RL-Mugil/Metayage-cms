<?php

namespace App\Http\Controllers;

use App\Jobs\ZohoSettlementWriteback;
use App\Models\PatentInvoiceIn;
use App\Models\RegisterPayment;
use App\Services\InvoiceSettlement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pending Payments actions: mark paid, request / decide a waiver, retry the Zoho write-back. */
class SettlementController extends Controller
{
    public function __construct(private readonly InvoiceSettlement $settlement) {}

    public function markPaid(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date|before_or_equal:today',
            'mode' => 'required|in:'.implode(',', InvoiceSettlement::MODES),
            'reference' => 'nullable|string|max:120',
            // USD (export) receipts: the rate the bank credited at, and the foreign-exchange realisation proof.
            'receipt_rate' => 'nullable|numeric|min:1|max:1000',
            'firc_number' => 'nullable|string|max:80', 'firc_date' => 'nullable|date',
            'remittance_reference' => 'nullable|string|max:120', 'bank_charges' => 'nullable|numeric|min:0',
        ]);
        $invoice = $this->invoice($request, $id);
        $payment = $this->settlement->markPaid($invoice, (float) $data['amount'], $data['date'], $data['mode'], $data['reference'] ?? null,
            $request->user(), $request->ip(), $request->userAgent(), array_intersect_key($data, array_flip(['receipt_rate', 'firc_number', 'firc_date', 'remittance_reference', 'bank_charges'])));

        return response()->json(['ok' => true, 'payment_id' => $payment->id, 'invoice' => $invoice->fresh()->only(['id', 'balance_due', 'payment_status', 'settlement', 'zoho_writeback'])]);
    }

    /**
     * Marks several invoices paid in full in one go (USD Accounts: tick the invoices the bank has credited). Each is settled for its
     * whole balance through the same path as a single payment, so each locks its row, records its receipt and its ledger entry and is
     * audited. An invoice that is already paid, cancelled or out of reach is listed, not failed.
     */
    public function markPaidBulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer|distinct',
            'date' => 'required|date|before_or_equal:today',
            'mode' => 'required|in:'.implode(',', InvoiceSettlement::MODES),
            'reference' => 'nullable|string|max:120',
        ]);
        abort_unless(InvoiceSettlement::canPay($request->user()), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can mark invoices paid.');
        $paid = [];
        $skipped = [];
        foreach ($data['ids'] as $id) {
            try {
                $invoice = $this->invoice($request, (int) $id);
                $balance = (float) $invoice->balance_due;
                if ($invoice->type !== 'invoice' || in_array($invoice->status, ['Draft', 'Cancelled'], true) || $balance <= 0.009) {
                    $skipped[] = ['id' => (int) $id, 'number' => $invoice->invoice_uin, 'reason' => $balance <= 0.009 ? 'Nothing left to pay' : 'Not an issued invoice'];

                    continue;
                }
                $this->settlement->markPaid($invoice, $balance, $data['date'], $data['mode'], $data['reference'] ?? null, $request->user(), $request->ip(), $request->userAgent());
                $paid[] = ['id' => (int) $id, 'number' => $invoice->invoice_uin, 'amount' => $balance];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                $skipped[] = ['id' => (int) $id, 'number' => null, 'reason' => $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException ? 'Not found' : $e->getMessage()];
            }
        }

        return response()->json(['paid' => $paid, 'skipped' => $skipped]);
    }

    public function requestWaiver(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['amount' => 'required|numeric|min:0.01', 'reason' => 'required|string|max:1000']);
        $invoice = $this->invoice($request, $id);
        $this->settlement->requestWaiver($invoice, (float) $data['amount'], $data['reason'], $request->user(), $request->ip(), $request->userAgent());

        return response()->json(['ok' => true]);
    }

    public function decideWaiver(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['approve' => 'required|boolean', 'note' => 'nullable|string|max:500']);
        $invoice = $this->invoice($request, $id);
        $this->settlement->decideWaiver($invoice, (bool) $data['approve'], $request->user(), $data['note'] ?? null, $request->ip(), $request->userAgent());

        return response()->json(['ok' => true, 'invoice' => $invoice->fresh()->only(['id', 'balance_due', 'payment_status', 'settlement', 'zoho_writeback'])]);
    }

    /** Try the Zoho write-back again after a failure. */
    public function retryZoho(Request $request, int $id): JsonResponse
    {
        abort_unless(InvoiceSettlement::canPay($request->user()), 403);
        $invoice = $this->invoice($request, $id);
        abort_unless($invoice->zoho_writeback === 'failed', 422, 'Nothing to retry.');
        $pending = RegisterPayment::where('patent_invoice_in_id', $invoice->id)->where('source', 'portal')->where('zoho_payment_id', 'like', 'portal:%')->latest('id')->first();
        $invoice->update(['zoho_writeback' => 'pending', 'zoho_writeback_error' => null]);
        if ($pending) {
            ZohoSettlementWriteback::dispatch($invoice->id, 'payment', $pending->id);
        } elseif ($invoice->settlement === 'waived') {
            ZohoSettlementWriteback::dispatch($invoice->id, 'writeoff');
        } else {
            $invoice->update(['zoho_writeback' => 'done']);
        }

        return response()->json(['ok' => true]);
    }

    /** Staff only, and galvanizers only within their circle. */
    /** Reverses one recorded payment (a mistake or a bounced wire). Reason required; logged; the balance comes back. */
    public function reversePayment(Request $request, int $paymentId): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:300']);
        $payment = RegisterPayment::findOrFail($paymentId);
        $this->invoice($request, (int) $payment->patent_invoice_in_id);   // same reach checks as marking paid
        $this->settlement->reversePayment($payment, $data['reason'], $request->user(), $request->ip(), $request->userAgent());

        return response()->json(['ok' => true, 'invoice' => PatentInvoiceIn::find($payment->patent_invoice_in_id)?->only(['id', 'balance_due', 'payment_status', 'settlement'])]);
    }

    private function invoice(Request $request, int $id): PatentInvoiceIn
    {
        $user = $request->user();
        abort_if($user->isClientRole() || $user->isInventor(), 403);
        $invoice = PatentInvoiceIn::findOrFail($id);
        if ($user->isGalvanizer()) {
            $scope = \App\Models\Project::whereKey($invoice->project_id);
            $user->applyProjectScope($scope);
            abort_unless($invoice->project_id && $scope->exists(), 403);
        }

        return $invoice;
    }
}
