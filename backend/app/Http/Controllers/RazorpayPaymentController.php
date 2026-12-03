<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\PatentInvoiceIn;
use App\Models\RegisterPayment;
use App\Models\RazorpayOrder;
use App\Services\InvoiceSettlement;
use App\Services\RazorpayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RazorpayPaymentController extends Controller
{
    public function __construct(private readonly RazorpayService $razorpay, private readonly InvoiceSettlement $settlement) {}

    public function config(): JsonResponse
    {
        return response()->json(array_merge(ClientHubController::paymentDetails(), ['razorpay' => $this->razorpay->publicConfig()]));
    }

    public function createOrder(Request $request, int $id): JsonResponse
    {
        $client = $this->client($request);
        $invoice = PatentInvoiceIn::whereKey($id)->where('client_id', $client->id)
            ->where(fn ($q) => $q->where('type', 'invoice')->orWhere(fn ($quote) => $quote->where('type', 'quote')->whereIn('status', ['Sent', 'Accepted'])))
            ->firstOrFail();
        return response()->json($this->razorpay->createOrder($invoice, $request->user()));
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['razorpay_order_id' => 'required|string|max:80', 'razorpay_payment_id' => 'required|string|max:80', 'razorpay_signature' => 'required|string|max:255']);
        $client = $this->client($request);
        $order = RazorpayOrder::where('razorpay_order_id', $data['razorpay_order_id'])->where('client_id', $client->id)->firstOrFail();
        $verified = $this->razorpay->verifyCheckout($order->razorpay_order_id, $data['razorpay_payment_id'], $data['razorpay_signature']);
        $this->settlement->recordGatewayPayment($verified->invoice, (float) $verified->invoice_amount, $verified->razorpay_payment_id, $verified->razorpay_payment_id, $request->ip());
        return response()->json(['ok' => true, 'message' => 'Payment received and invoice updated.']);
    }

    public function webhook(Request $request): JsonResponse
    {
        $body = $request->getContent();
        abort_unless($this->razorpay->verifyWebhook($body, (string) $request->header('X-Razorpay-Signature')), 403, 'Invalid Razorpay webhook signature.');
        $payload = json_decode($body, true) ?: [];
        if (($payload['event'] ?? null) === 'payment.captured') {
            $payment = $payload['payload']['payment']['entity'] ?? [];
            $order = RazorpayOrder::where('razorpay_order_id', $payment['order_id'] ?? '')->first();
            if ($order && $order->status !== 'paid') {
                abort_unless((int) ($payment['amount'] ?? 0) === (int) round((float) $order->amount * 100), 422, 'Razorpay webhook amount mismatch.');
                $order->update(['razorpay_payment_id' => $payment['id'] ?? null, 'status' => 'paid', 'paid_at' => now(), 'payload' => $payload]);
                $this->settlement->recordGatewayPayment($order->invoice, (float) $order->invoice_amount, (string) ($payment['id'] ?? ''), (string) ($payment['id'] ?? ''), $request->ip());
            }
        } elseif (($payload['event'] ?? null) === 'payment.failed') {
            $payment = $payload['payload']['payment']['entity'] ?? [];
            RazorpayOrder::where('razorpay_order_id', $payment['order_id'] ?? '')->update(['status' => 'failed', 'payload' => $payload]);
        }
        return response()->json(['ok' => true]);
    }

    public function revokeTestPayment(Request $request, string $paymentId): JsonResponse
    {
        $order = RazorpayOrder::where('razorpay_payment_id', $paymentId)->firstOrFail();
        abort_unless($order->mode === 'test', 403, 'Only payments created in Test Mode can be revoked from the portal.');
        $payment = RegisterPayment::where('zoho_payment_id', 'razorpay:'.$paymentId)->firstOrFail();
        $this->settlement->voidGatewayPayment($payment, $request->user(), $request->ip(), $request->userAgent());
        $order->update(['status' => 'revoked']);
        return response()->json(['ok' => true, 'message' => 'Test payment revoked in the portal.']);
    }

    private function client(Request $request): Client
    {
        $user = $request->user();
        abort_unless($user->isClientRole(), 403);
        $client = $request->attributes->get('portal_client') ?? Client::forUser($user);
        abort_unless($client, 403, 'No client record linked to your account.');
        return $client;
    }
}
