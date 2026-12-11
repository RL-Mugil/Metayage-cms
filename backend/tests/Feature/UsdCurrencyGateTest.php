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
}
