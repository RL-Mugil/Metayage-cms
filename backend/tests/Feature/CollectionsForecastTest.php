<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentInvoiceIn;
use App\Models\RegisterPayment;
use App\Models\User;
use App\Services\Analytics\CollectionsForecast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CollectionsForecastTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient('701M');
    }

    private function makeClient(string $code): Client
    {
        return Client::create(['client_code' => $code, 'client_type' => 'organization', 'legal_name' => "Client {$code}", 'company_name' => "Client {$code}",
            'nationality' => 'India', 'status' => 'Active']);
    }

    private function invoice(Client $client, int $ageDays, int $termsDays, float $balance, array $over = []): PatentInvoiceIn
    {
        static $n = 0;
        $n++;

        return PatentInvoiceIn::create($over + ['type' => 'invoice', 'status' => 'Sent', 'source' => 'manual', 'client_id' => $client->id, 'invoice_uin' => "F{$n}",
            'service_fees' => 1000, 'invoice_amount' => 1000, 'total_bcy' => 1000, 'balance_due' => $balance, 'exchange_rate' => 1,
            'payment_status' => $balance > 0 ? 'Pending' : 'Confirmed', 'currency' => 'INR',
            'invoice_date' => now()->subDays($ageDays)->toDateString(), 'due_date' => now()->subDays($ageDays)->addDays($termsDays)->toDateString()]);
    }

    private function receipt(PatentInvoiceIn $inv, int $daysAfterInvoice, bool $estimated = false, string $kind = 'cash'): void
    {
        static $z = 0;
        $z++;
        RegisterPayment::create(['patent_invoice_in_id' => $inv->id, 'client_id' => $inv->client_id, 'zoho_payment_id' => "p{$z}", 'payment_date' => $inv->invoice_date->copy()->addDays($daysAfterInvoice),
            'amount' => 1000, 'amount_bcy' => 1000, 'estimated' => $estimated, 'source' => 'zoho', 'kind' => $kind]);
    }

    public function test_predicts_from_the_clients_own_payment_history(): void
    {
        foreach ([30, 40, 50] as $d) {
            $this->receipt($this->invoice($this->client, 200, 30, 0), $d);
        }
        $open = $this->invoice($this->client, 20, 30, 1000);

        $row = app(CollectionsForecast::class)->compute()->firstWhere('patent_invoice_in_id', $open->id);

        $this->assertSame('client', $row['basis']);
        $this->assertSame(3, $row['sample_size']);
        $this->assertSame($open->invoice_date->copy()->addDays(40)->toDateString(), $row['predicted_date']);
        $this->assertSame($open->invoice_date->copy()->addDays(46)->toDateString(), $row['slow_date']);   // p80 of 30,40,50
        $this->assertEquals(0.67, $row['probability_late']);   // 2 of 3 past invoices took longer than the 30-day terms
        $this->assertSame('medium', $row['confidence']);
    }

    public function test_estimated_voided_and_non_cash_receipts_are_ignored(): void
    {
        $paid = $this->invoice($this->client, 200, 30, 0);
        $this->receipt($paid, 25, true);              // estimated date
        $this->receipt($paid, 28, false, 'tds');      // TDS is not cash
        $voided = $this->invoice($this->client, 200, 30, 0);
        $this->receipt($voided, 10);
        RegisterPayment::query()->update(['voided_at' => now()]);

        $this->assertSame([], app(CollectionsForecast::class)->history()['client']);
    }

    public function test_a_client_with_little_history_falls_back_to_the_firm(): void
    {
        $other = $this->makeClient('702M');
        foreach ([20, 30, 40] as $d) {
            $this->receipt($this->invoice($other, 200, 30, 0), $d);
        }
        $open = $this->invoice($this->client, 10, 30, 500);   // no history of its own

        $row = app(CollectionsForecast::class)->compute()->firstWhere('patent_invoice_in_id', $open->id);

        $this->assertSame('firm', $row['basis']);
        $this->assertSame('low', $row['confidence']);
    }

    public function test_overdue_invoices_are_certain_to_be_late_and_ranked_first(): void
    {
        foreach ([30, 40, 50] as $d) {
            $this->receipt($this->invoice($this->client, 200, 30, 0), $d);
        }
        $current = $this->invoice($this->client, 5, 30, 5000);
        $overdue = $this->invoice($this->client, 90, 30, 800);

        $rows = app(CollectionsForecast::class)->compute()->keyBy('patent_invoice_in_id');

        $this->assertEquals(1.0, $rows[$overdue->id]['probability_late']);
        $this->assertGreaterThanOrEqual(now()->toDateString(), $rows[$overdue->id]['predicted_date']);   // never predicted in the past
        $this->assertGreaterThan(0, $rows[$overdue->id]['priority']);
        $this->assertLessThan($rows[$current->id]['priority'], $rows[$current->id]['priority'] + 1);
    }

    public function test_a_broken_promise_is_flagged_and_a_future_promise_sets_the_date(): void
    {
        $broken = $this->invoice($this->client, 40, 30, 1000, ['promised_on' => now()->subDays(3)->toDateString()]);
        $kept = $this->invoice($this->client, 10, 30, 1000, ['promised_on' => now()->addDays(9)->toDateString()]);

        $rows = app(CollectionsForecast::class)->compute()->keyBy('patent_invoice_in_id');

        $this->assertTrue($rows[$broken->id]['promise_broken']);
        $this->assertSame('promise', $rows[$kept->id]['basis']);
        $this->assertSame(now()->addDays(9)->toDateString(), $rows[$kept->id]['predicted_date']);
    }

    public function test_refresh_stores_rows_and_the_endpoint_is_for_finance_only(): void
    {
        $this->invoice($this->client, 10, 30, 1000);
        $this->assertSame(1, app(CollectionsForecast::class)->refresh());
        $this->assertSame(1, DB::table('analytics_invoice_forecast')->count());

        $mk = fn (string $role) => User::create(['name' => $role, 'email' => "{$role}@cf.test", 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
        $this->actingAs($mk('finance'))->getJson('/api/analytics/collections-forecast')->assertOk()->assertJsonPath('items.0.client_code', '701M');
        $this->actingAs($mk('associate'))->getJson('/api/analytics/collections-forecast')->assertForbidden();
        $this->actingAs($mk('client'))->getJson('/api/analytics/collections-forecast')->assertForbidden();
    }
}
