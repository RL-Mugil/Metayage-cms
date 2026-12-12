<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ExchangeRate;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\User;
use App\Services\Fx\FxRateService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsdExportBillingTest extends TestCase
{
    use RefreshDatabase;

    private function partner(): User
    {
        return User::create(['name' => 'Partner', 'email' => 'p@test.local', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
    }

    private function caseFor(string $code, string $state = 'Karnataka'): Project
    {
        $client = Client::create(['company_name' => "Client {$code}", 'client_code' => $code, 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active', 'state' => $state]);

        return Project::create(['project_code' => "{$code}001USPRD", 'docket_number' => "{$code}001USPRD", 'project_name' => 'Case', 'client_id' => $client->id,
            'project_type' => 'Patent', 'patent_office_code' => 'US', 'service_code' => 'PRD', 'status' => 'Open']);
    }

    private function rate(float $rate = 90.0, ?Carbon $publishedAt = null, ?string $date = null): ExchangeRate
    {
        return ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $rate, 'rate_date' => $date ?? now('Asia/Kolkata')->toDateString(),
            'published_at' => $publishedAt ?? now()->subHour(), 'source' => 'Test feed']);
    }

    private function payload(Project $project, array $extra = []): array
    {
        return array_merge(['type' => 'invoice', 'project_id' => $project->id, 'docket_number' => $project->docket_number, 'invoice_date' => now()->toDateString(),
            'patent_office_fees' => 100, 'service_fees' => 1000, 'other_expenses' => 0], $extra);
    }

    public function test_the_fourth_character_of_the_client_code_decides_the_billing_currency(): void
    {
        $this->assertSame('USD', Client::currencyForCode('B32Y'));
        $this->assertSame('INR', Client::currencyForCode('940M'));
        $project = $this->caseFor('B32Y');
        $this->assertSame('USD', $project->client->fresh()->billing_currency);
        $this->assertTrue($project->client->isForeign());
    }

    public function test_foreign_client_document_is_usd_with_no_gst_a_forex_line_and_a_frozen_rate(): void
    {
        Sanctum::actingAs($this->partner());
        $this->rate(90.0);
        $project = $this->caseFor('B32Y');

        $res = $this->postJson('/api/patent-invoices/in', $this->payload($project, ['currency' => 'INR', 'state_of_supply' => 'Karnataka']))->assertCreated();

        $res->assertJsonPath('currency', 'USD')->assertJsonPath('supply_type', 'export_lut');
        $this->assertEquals(0, $res->json('cgst_amount') + $res->json('sgst_amount') + $res->json('igst_amount'));
        $this->assertEquals(27.5, $res->json('forex_charge_amount'));            // 2.5% of 1100
        $this->assertEquals(1127.5, $res->json('invoice_amount'));
        $this->assertEquals(90.0, $res->json('exchange_rate'));
        $this->assertEquals(101475.0, $res->json('total_bcy'));

        // A later rate move does not change an issued document.
        $this->rate(95.0, now());
        $this->putJson('/api/patent-invoices/in/'.$res->json('id'), ['remarks' => 'edited'])->assertOk()->assertJsonPath('exchange_rate', '90.000000');
    }

    public function test_indian_client_is_unchanged_inr_with_gst(): void
    {
        Sanctum::actingAs($this->partner());
        $this->rate(90.0);
        $project = $this->caseFor('940M');

        $res = $this->postJson('/api/patent-invoices/in', $this->payload($project, ['state_of_supply' => 'Karnataka']))->assertCreated();

        $res->assertJsonPath('currency', 'INR')->assertJsonPath('supply_type', 'domestic');
        $this->assertEquals(90.0, $res->json('cgst_amount'));
        $this->assertEquals(0, $res->json('forex_charge_amount'));
    }

    public function test_a_foreign_document_needs_a_rate_and_a_hand_entered_rate_needs_a_reason(): void
    {
        Sanctum::actingAs($this->partner());
        $project = $this->caseFor('B32Y');

        $this->postJson('/api/patent-invoices/in', $this->payload($project))->assertUnprocessable();
        $this->postJson('/api/patent-invoices/in', $this->payload($project, ['exchange_rate' => 88.5]))->assertUnprocessable();

        $res = $this->postJson('/api/patent-invoices/in', $this->payload($project, ['exchange_rate' => 88.5, 'rate_override_reason' => 'Agreed with client']))->assertCreated();
        $res->assertJsonPath('rate_overridden', true);
        $this->assertEquals(88.5, $res->json('exchange_rate'));
    }

    public function test_the_rate_in_force_follows_the_ist_publish_time(): void
    {
        $fx = new FxRateService();
        $this->rate(90.0, Carbon::parse('2026-12-09 08:15:00', 'UTC'), '2026-12-09');     // 13:45 IST on the 9th
        $this->rate(91.0, Carbon::parse('2026-12-10 08:15:00', 'UTC'), '2026-12-10');     // 13:45 IST on the 10th

        $this->assertSame(90.0, $fx->at(Carbon::parse('2026-12-10 07:00:00', 'UTC'))['rate']);   // 12:30 IST, before the day's rate
        $this->assertSame(91.0, $fx->at(Carbon::parse('2026-12-10 09:00:00', 'UTC'))['rate']);   // 14:30 IST, after it
        $this->assertTrue($fx->at(Carbon::parse('2026-12-14 09:00:00', 'UTC'))['stale']);        // Monday, last rate Thursday
    }

    public function test_the_usd_register_is_kept_apart_from_inr(): void
    {
        Sanctum::actingAs($this->partner());
        $this->rate(90.0);
        $this->postJson('/api/patent-invoices/in', $this->payload($this->caseFor('B32Y')))->assertCreated();
        $this->postJson('/api/patent-invoices/in', $this->payload($this->caseFor('940M')))->assertCreated();

        $this->assertSame(1, $this->getJson('/api/patent-invoices/in?currency_group=usd')->json('total'));
        $this->assertSame(1, $this->getJson('/api/patent-invoices/in?currency_group=inr')->json('total'));
        $this->assertSame(2, PatentInvoiceIn::count());
    }

    public function test_only_finance_can_enter_a_rate_and_only_admins_change_settings(): void
    {
        Sanctum::actingAs(User::create(['name' => 'A', 'email' => 'a@test.local', 'password' => bcrypt('password'), 'role' => 'associate', 'status' => 'Active']));
        $this->postJson('/api/usd-billing/rate', ['rate' => 90, 'note' => 'manual'])->assertForbidden();
        $this->putJson('/api/usd-billing/settings', ['forex_charge_pct' => 2.5])->assertForbidden();

        Sanctum::actingAs($this->partner());
        $this->postJson('/api/usd-billing/rate', ['rate' => 90, 'note' => 'feed down'])->assertCreated();
        $this->putJson('/api/usd-billing/settings', ['forex_charge_pct' => 3, 'lut_number' => 'AD290000000001A'])->assertOk()->assertJsonPath('forex_charge_pct', 3);
    }
}
