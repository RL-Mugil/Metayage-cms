<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\Fx\FxRateService;
use App\Support\DataAccess;
use App\Support\UsdBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** USD (export of services) billing: the current rate, a manual rate, and the LUT / forex / SAC / bank settings. */
class UsdBillingController extends Controller
{
    public function context(Request $request, FxRateService $fx)
    {
        abort_unless(DataAccess::canActOnFinance($request->user()) || $request->user()->isGalvanizer(), 403);

        return response()->json(['settings' => UsdBilling::settings(), 'rate' => $fx->at(now())]);
    }

    /** The quotation or invoice as a PDF (USD documents only; they are issued from the portal, not Zoho Books). */
    public function pdf(Request $request, int $id, \App\Services\UsdInvoicePdf $pdf)
    {
        $doc = $this->document($request, $id);
        $file = $pdf->render($doc);

        return response($file['bytes'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']);
    }

    /** Emails the document, PDF attached, to the client's contacts. Draft and cancelled documents are not sent. */
    public function send(Request $request, int $id, \App\Services\UsdInvoicePdf $pdf)
    {
        $doc = $this->document($request, $id);
        abort_if(in_array($doc->status, ['Draft', 'Cancelled'], true), 422, 'Only issued documents can be emailed.');
        $v = $request->validate(['to' => 'nullable|array|max:10', 'to.*' => 'email']);
        $client = $doc->client;
        $to = ! empty($v['to']) ? $v['to'] : \App\Models\ClientContact::where('client_id', $doc->client_id)->whereNotNull('email')->pluck('email')->unique()->values()->all();
        abort_if($to === [], 422, 'This client has no contact with an email address.');
        $file = $pdf->render($doc);
        \Illuminate\Support\Facades\Mail::to($to)->send(new \App\Mail\UsdDocumentMail($doc, (string) ($client?->legal_name ?: $client?->company_name ?: 'Sir or Madam'), $file['bytes'], $file['name']));
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'email_usd_document', 'subject_type' => 'PatentInvoiceIn', 'subject_id' => $doc->id,
            'metadata' => ['to' => $to, 'number' => $doc->invoice_uin], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(['sent_to' => $to]);
    }

    private function document(Request $request, int $id): \App\Models\PatentInvoiceIn
    {
        abort_unless(DataAccess::canActOnFinance($request->user()), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can issue USD documents.');
        $doc = \App\Models\PatentInvoiceIn::with('client')->findOrFail($id);
        abort_unless($doc->currency && $doc->currency !== 'INR', 404, 'This is not a USD account document.');

        return $doc;
    }

    /** Finance enters a rate by hand (provider down, or an agreed rate). Becomes the rate for documents raised from now. */
    public function storeRate(Request $request, FxRateService $fx)
    {
        $user = $request->user();
        abort_unless(DataAccess::canActOnFinance($user), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can enter a rate.');
        $v = $request->validate(['rate' => 'required|numeric|min:1|max:1000', 'note' => 'required|string|min:3|max:200', 'rate_date' => 'nullable|date']);

        $row = DB::transaction(function () use ($v, $user, $fx, $request) {
            $row = $fx->manual((float) $v['rate'], $v['note'], $user->id, $v['rate_date'] ?? null);
            AuditLog::create(['user_id' => $user->id, 'action' => 'usd_rate_entered', 'subject_type' => 'ExchangeRate', 'subject_id' => $row->id,
                'metadata' => ['rate' => $v['rate'], 'note' => $v['note']], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

            return $row;
        });

        return response()->json(['rate' => $fx->at(now()), 'id' => $row->id], 201);
    }

    /** The FIRC / bank realisation certificate usually arrives after the money: attach it to the receipt later. */
    /** The payments recorded on a document, newest first, including reversed ones (shown struck through). */
    public function payments(Request $request, int $id)
    {
        $doc = $this->document($request, $id);

        return response()->json(\App\Models\RegisterPayment::where('patent_invoice_in_id', $doc->id)->where('kind', \App\Models\RegisterPayment::CASH)
            ->orderByDesc('payment_date')->orderByDesc('id')->get(['id', 'payment_date', 'amount', 'currency', 'exchange_rate', 'amount_bcy', 'payment_mode', 'reference',
                'firc_number', 'firc_date', 'remittance_reference', 'bank_charges', 'voided_at', 'void_reason']));
    }

    public function updateFirc(Request $request, int $paymentId)
    {
        $user = $request->user();
        abort_unless(DataAccess::canActOnFinance($user), 403);
        $v = $request->validate(['firc_number' => 'required|string|max:80', 'firc_date' => 'required|date', 'remittance_reference' => 'nullable|string|max:120', 'bank_charges' => 'nullable|numeric|min:0']);
        $payment = \App\Models\RegisterPayment::where('currency', 'USD')->findOrFail($paymentId);

        DB::transaction(function () use ($payment, $v, $user, $request) {
            $payment->update($v);
            AuditLog::create(['user_id' => $user->id, 'action' => 'usd_firc_recorded', 'subject_type' => 'RegisterPayment', 'subject_id' => $payment->id,
                'metadata' => $v, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json($payment->fresh());
    }

    public function updateSettings(Request $request)
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['super_admin', 'partner'], true), 403);
        $v = $request->validate([
            'forex_charge_pct' => 'required|numeric|min:0|max:20',
            'lut_number' => 'nullable|string|max:60', 'lut_date' => 'nullable|date',
            'sac_code' => 'nullable|string|max:12', 'place_of_supply' => 'nullable|string|max:60',
            'realisation_alert_days' => 'nullable|integer|min:1|max:1000',
            'bank' => 'nullable|array', 'bank.account_name' => 'nullable|string|max:150', 'bank.bank_name' => 'nullable|string|max:150',
            'bank.account_number' => 'nullable|string|max:60', 'bank.swift' => 'nullable|string|max:20', 'bank.iban' => 'nullable|string|max:40',
            'bank.branch' => 'nullable|string|max:150', 'bank.address' => 'nullable|string|max:300', 'bank.note' => 'nullable|string|max:300',
        ]);
        $value = array_merge(UsdBilling::DEFAULTS, $v);

        DB::transaction(function () use ($value, $user, $request) {
            DB::table('system_settings')->updateOrInsert(['key' => 'usd_billing'], ['value' => json_encode($value), 'updated_at' => now()]);
            AuditLog::create(['user_id' => $user->id, 'action' => 'update_usd_billing', 'metadata' => $value, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });
        Cache::forget('system_settings_shared');

        return response()->json($value);
    }
}
