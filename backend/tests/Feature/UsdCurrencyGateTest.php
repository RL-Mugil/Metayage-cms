<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ExchangeRate;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** USD and INR accounts are gated apart on Pending Payments, the Financial Suite KPI cards and the dashboard. */
class UsdCurrencyGateTest extends TestCase
{
    use RefreshDatabase;

    private function partner(): User
    {
        return User::create(['name' => 'Partner', 'email' => 'p@test.local', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
    }

    private function invoice(string $code, string $currency, float $amount, float $rate): PatentInvoiceIn
    {
        $client = Client::create(['company_name' => "Client {$code}", 'client_code' => $code, 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active', 'state' => 'Karnataka']);
        $project = Project::create(['project_code' => "{$code}001USPRD", 'docket_number' => "{$code}001USPRD", 'project_name' => 'Case', 'client_id' => $client->id,
            'project_type' => 'Patent', 'patent_office_code' => 'US', 'service_code' => 'PRD', 'status' => 'Open']);

        return PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'client_id' => $client->id, 'project_id' => $project->id, 'docket_number' => $project->docket_number,
            'invoice_uin' => "INV-{$code}", 'payment_status' => 'Pending', 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(10)->toDateString(), 'currency' => $currency,
            'invoice_amount' => $amount, 'balance_due' => $amount, 'exchange_rate' => $rate, 'total_bcy' => round($amount * $rate, 2), 'source' => 'portal']);
    }

    public function test_pending_payments_are_split_by_currency_group(): void
    {
        Sanctum::actingAs($this->partner());
        $this->invoice('940M', 'INR', 10000, 1);
        $this->invoice('B32Y', 'USD', 500, 90);

        $usd = $this->getJson('/api/pending-payments?currency_group=usd')->assertOk();
        $this->assertSame(1, $usd->json('total'));
        $this->assertSame('USD', $usd->json('data.0.currency'));

        $inr = $this->getJson('/api/pending-payments?currency_group=inr')->assertOk();
        $this->assertSame(1, $inr->json('total'));
        $this->assertSame('INR', $inr->json('data.0.currency'));
    }

    public function test_financial_stats_keep_usd_native_and_out_of_the_inr_cards(): void
    {
        Sanctum::actingAs($this->partner());
        $this->invoice('940M', 'INR', 10000, 1);
        $this->invoice('B32Y', 'USD', 500, 90);

        $inr = $this->getJson('/api/financial/stats?currency_group=inr')->assertOk();
        $usd = $this->getJson('/api/financial/stats?currency_group=usd')->assertOk();

        $this->assertEquals(10000, $inr->json('total_billed'));     // the USD invoice is not converted into the rupee card
        $this->assertEquals(500, $usd->json('total_billed'));        // native USD, no conversion
        $this->assertEquals(500, $usd->json('total_outstanding'));
    }

    public function test_dashboard_carries_a_separate_usd_block(): void
    {
        Sanctum::actingAs($this->partner());
        $this->invoice('940M', 'INR', 10000, 1);
        $this->invoice('B32Y', 'USD', 500, 90);

        $metrics = $this->getJson('/api/dashboard/metrics')->assertOk()->json('metrics');
        $this->assertEquals(10000, $metrics['zoho_outstanding']);
        $this->assertEquals(500, $metrics['usd']['outstanding']);
    }

    public function test_usd_payment_records_firc_and_the_bank_credited_rate(): void
    {
        Sanctum::actingAs($this->partner());
        $invoice = $this->invoice('B32Y', 'USD', 500, 90);

        $this->postJson("/api/pending-payments/{$invoice->id}/mark-paid", ['amount' => 500, 'date' => now()->toDateString(), 'mode' => 'Wire (SWIFT)',
            'receipt_rate' => 91.5, 'firc_number' => 'FIRC-77', 'firc_date' => now()->toDateString(), 'bank_charges' => 12.5])->assertSuccessful();

        $payment = \App\Models\RegisterPayment::where('patent_invoice_in_id', $invoice->id)->firstOrFail();
        $this->assertSame('FIRC-77', $payment->firc_number);
        $this->assertEquals(45750.0, (float) $payment->amount_bcy);   // 500 x 91.5
    }

    public function test_renewal_document_for_a_foreign_client_is_usd_zero_rated_with_the_forex_line(): void
    {
        ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => 90, 'rate_date' => now('Asia/Kolkata')->toDateString(), 'published_at' => now()->subHour(), 'source' => 'Test feed']);

        $doc = \App\Support\UsdBilling::renewalDocument(9000, 18000, 'INR');   // fee cards are held in rupees
        $this->assertSame('USD', $doc['currency']);
        $this->assertEquals(100.0, $doc['patent_office_fees']);
        $this->assertEquals(200.0, $doc['service_fees']);
        $this->assertEquals(7.5, $doc['forex_charge_amount']);                  // 2.5% of 300
        $this->assertEquals(307.5, $doc['invoice_amount']);
        $this->assertEquals(27675.0, $doc['total_bcy']);
        $this->assertEquals(0, $doc['igst_amount'] + $doc['cgst_amount'] + $doc['sgst_amount']);
        $this->assertSame('export_lut', $doc['supply_type']);

        $this->assertEquals(307.5, \App\Support\UsdBilling::renewalDocument(100, 200, 'USD')['invoice_amount']);
        $this->assertNull(\App\Support\UsdBilling::renewalDocument(100, 200, 'EUR'));   // other currencies are priced by hand
    }

    public function test_converting_a_usd_quote_takes_the_rate_in_force_today(): void
    {
        Sanctum::actingAs($this->partner());
        ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => 90, 'rate_date' => now('Asia/Kolkata')->toDateString(), 'published_at' => now()->subHours(3), 'source' => 'Test feed']);
        $client = Client::create(['company_name' => 'Client B32Y', 'client_code' => 'B32Y', 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);
        $project = Project::create(['project_code' => 'B32Y001USPRD', 'docket_number' => 'B32Y001USPRD', 'project_name' => 'Case', 'client_id' => $client->id,
            'project_type' => 'Patent', 'patent_office_code' => 'US', 'service_code' => 'PRD', 'status' => 'Open']);

        $quote = $this->postJson('/api/patent-invoices/in', ['type' => 'quote', 'project_id' => $project->id, 'docket_number' => $project->docket_number,
            'invoice_date' => now()->toDateString(), 'patent_office_fees' => 100, 'service_fees' => 1000, 'other_expenses' => 0])->assertCreated();
        $this->assertEquals(90.0, $quote->json('exchange_rate'));

        ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => 95, 'rate_date' => now('Asia/Kolkata')->toDateString(), 'published_at' => now()->subMinute(), 'source' => 'Test feed']);
        $invoice = $this->postJson('/api/patent-invoices/in/'.$quote->json('id').'/convert', ['override_reason' => 'test'])->assertCreated();

        $this->assertEquals(95.0, $invoice->json('exchange_rate'));
        $this->assertEquals(round(1127.5 * 95, 2), $invoice->json('total_bcy'));
        $this->assertEquals(1127.5, $invoice->json('invoice_amount'));          // the USD amount does not move
    }

    public function test_a_usd_clients_billing_summary_is_in_dollars(): void
    {
        $partner = $this->partner();
        $invoice = $this->invoice('B32Y', 'USD', 500, 90);
        $client = Client::findOrFail($invoice->client_id);

        $data = \App\Http\Controllers\ClientBillingController::build($client, $partner);

        $this->assertSame('USD', $data['currency']);
        $this->assertEquals(500, $data['summary']['unpaid_invoices']);
        $this->assertEquals(500, $data['summary']['total_receivable']);
        $this->assertSame('USD', $data['unpaid'][0]['currency']);
    }

    public function test_the_payment_details_carry_the_usd_wire_bank(): void
    {
        \Illuminate\Support\Facades\DB::table('system_settings')->updateOrInsert(['key' => 'usd_billing'], ['value' => json_encode(['bank' => ['bank_name' => 'Test Bank', 'swift' => 'TESTUS33']]), 'updated_at' => now(), 'created_at' => now()]);

        $this->assertSame('TESTUS33', \App\Http\Controllers\ClientHubController::paymentDetails()['usd_bank']['swift']);
    }
}
