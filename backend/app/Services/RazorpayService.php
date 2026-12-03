<?php

namespace App\Services;

use App\Http\Controllers\ClientHubController;
use App\Models\PatentInvoiceIn;
use App\Models\RazorpayOrder;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class RazorpayService
{
    private const PLATFORM_FEE_RATE = 0.02;
    private const GST_ON_PLATFORM_FEE = 0.18;

    private const EFFECTIVE_FEE_RATE = self::PLATFORM_FEE_RATE * (1 + self::GST_ON_PLATFORM_FEE);
    private function settings(): array
    {
        $raw = DB::table('system_settings')->where('key', 'payment_details')->value('value');
        return $raw ? (json_decode($raw, true) ?: []) : [];
    }

    private function credentials(): array
    {
        $s = $this->settings();
        $secret = filled($s['razorpay_key_secret_encrypted'] ?? null) ? Crypt::decryptString($s['razorpay_key_secret_encrypted']) : null;
        $webhook = filled($s['razorpay_webhook_secret_encrypted'] ?? null) ? Crypt::decryptString($s['razorpay_webhook_secret_encrypted']) : null;
        abort_unless(($s['razorpay_enabled'] ?? false) && filled($s['razorpay_key_id'] ?? null) && $secret, 422, 'Razorpay is not configured by the administrator.');
        return [$s, (string) $s['razorpay_key_id'], $secret, $webhook];
    }

    public function publicConfig(): array
    {
        $s = $this->settings();
        return [
            'enabled' => (bool) ($s['razorpay_enabled'] ?? false) && filled($s['razorpay_key_id'] ?? null) && filled($s['razorpay_key_secret_encrypted'] ?? null),
            'mode' => $s['razorpay_mode'] ?? 'test',
            'key_id' => $s['razorpay_key_id'] ?? null,
            'fee_notice' => $s['razorpay_fee_notice'] ?? ClientHubController::paymentDetails()['razorpay_fee_notice'],
        ];
    }

    public function createOrder(PatentInvoiceIn $invoice, User $user): array
    {
        [$settings, $keyId, $secret] = $this->credentials();
        abort_unless(($invoice->currency ?: 'INR') === 'INR', 422, 'Razorpay checkout is currently available for INR invoices only.');
        if ($invoice->type === 'quote') {
            abort_unless(PatentInvoiceIn::openQuotes()->whereKey($invoice->id)->exists(), 422, 'This quotation is no longer available for payment.');
            $quoteTotal = round((float) ($invoice->total_bcy ?? $invoice->invoice_amount), 2);
            $received = (float) \App\Models\RegisterPayment::cash()->where('patent_invoice_in_id', $invoice->id)->sum('amount');
            $invoiceAmount = round(max(0, $quoteTotal - $received), 2);
        } else {
            $invoiceAmount = round((float) ($invoice->balance_due ?? $invoice->invoice_amount), 2);
        }
        abort_if($invoiceAmount <= 0, 422, 'This invoice has nothing left to pay.');
        // Gross up the checkout amount so the invoice receives the requested net value
        // after Razorpay's 2% fee plus 18% GST on that fee (2.36% effective).
        $checkoutAmount = round($invoiceAmount / (1 - self::EFFECTIVE_FEE_RATE), 2);
        $feeAmount = round($checkoutAmount - $invoiceAmount, 2);
        $response = Http::withBasicAuth($keyId, $secret)->post('https://api.razorpay.com/v1/orders', [
            'amount' => (int) round($checkoutAmount * 100), 'currency' => 'INR', 'receipt' => 'MYPL-'.$invoice->id.'-'.Str::random(8),
            'payment_capture' => 1, 'notes' => ['invoice_id' => (string) $invoice->id, 'client_id' => (string) $invoice->client_id, 'invoice_uin' => (string) $invoice->invoice_uin],
        ]);
        if ($response->failed()) throw new RuntimeException('Razorpay could not create the payment order.');
        $order = $response->json();
        RazorpayOrder::create(['patent_invoice_in_id' => $invoice->id, 'client_id' => $invoice->client_id, 'razorpay_order_id' => $order['id'],
            'amount' => $checkoutAmount, 'invoice_amount' => $invoiceAmount, 'fee_amount' => $feeAmount, 'currency' => 'INR',
            'mode' => $settings['razorpay_mode'] ?? 'test', 'status' => 'created', 'payload' => $order]);
        return ['order_id' => $order['id'], 'amount_paise' => (int) round($checkoutAmount * 100), 'currency' => 'INR', 'key_id' => $keyId,
            'invoice_amount' => $invoiceAmount, 'fee_amount' => $feeAmount, 'checkout_amount' => $checkoutAmount,
            'name' => config('app.name', 'MYPL'), 'description' => 'Payment for '.$invoice->invoice_uin, 'fee_notice' => $this->publicConfig()['fee_notice']];
    }

    public function verifyCheckout(string $orderId, string $paymentId, string $signature): RazorpayOrder
    {
        [, $keyId, $secret] = $this->credentials();
        $expected = hash_hmac('sha256', $orderId.'|'.$paymentId, $secret);
        abort_unless(hash_equals($expected, $signature), 422, 'Razorpay signature verification failed.');
        $local = RazorpayOrder::where('razorpay_order_id', $orderId)->firstOrFail();
        if ($local->status === 'paid') return $local;
        $payment = Http::withBasicAuth($keyId, $secret)->get('https://api.razorpay.com/v1/payments/'.$paymentId);
        abort_unless($payment->successful(), 422, 'Razorpay payment could not be verified.');
        $data = $payment->json();
        abort_unless(($data['order_id'] ?? null) === $orderId && ($data['status'] ?? null) === 'captured' && (int) ($data['amount'] ?? 0) === (int) round((float) $local->amount * 100), 422, 'Razorpay payment verification did not match this invoice.');
        $local->update(['razorpay_payment_id' => $paymentId, 'signature' => $signature, 'status' => 'paid', 'paid_at' => now(), 'payload' => $data]);
        return $local->fresh();
    }

    public function verifyWebhook(string $body, string $signature): bool
    {
        $s = $this->settings();
        $secret = filled($s['razorpay_webhook_secret_encrypted'] ?? null) ? Crypt::decryptString($s['razorpay_webhook_secret_encrypted']) : null;
        return filled($secret) && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }
}
