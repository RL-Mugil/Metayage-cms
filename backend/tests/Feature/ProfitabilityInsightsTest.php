<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Realization, write-offs, attorney and matter-type views, trends and money-losing services. */
class ProfitabilityInsightsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $finance;

    private User $attorney;

    protected function setUp(): void
    {
        parent::setUp();
        $this->finance = $this->user('finance', 'f@pi.test');
        $this->attorney = $this->user('manager', 'a@pi.test');
        $this->client = Client::create(['client_code' => '601M', 'client_type' => 'organization', 'legal_name' => 'Beta Labs', 'company_name' => 'Beta Labs',
            'nationality' => 'India', 'status' => 'Active']);
        Sanctum::actingAs($this->finance);
        $this->putJson('/api/finance/time-cost-rates', ['default' => 1000])->assertOk();
    }

    private function user(string $role, string $email): User
    {
        return User::create(['name' => ucfirst($role).' '.$email, 'email' => $email, 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function matter(string $code, string $service, float $fees, float $hours, float $waived = 0): Project
    {
        $p = Project::create(['project_code' => $code, 'docket_number' => $code, 'client_id' => $this->client->id, 'project_type' => 'Patent', 'case_type' => 'Filing',
            'project_name' => $code, 'patent_office_code' => 'IN', 'service_code' => $service, 'status' => 'Open', 'assigned_manager_id' => $this->attorney->id]);
        PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'source' => 'manual', 'client_id' => $this->client->id, 'project_id' => $p->id,
            'invoice_uin' => $code.'/1', 'service_fees' => $fees, 'invoice_amount' => $fees, 'total_bcy' => $fees, 'balance_due' => 0, 'waived_amount' => $waived,
            'exchange_rate' => 1, 'payment_status' => 'Confirmed', 'invoice_date' => now()->subDays(40)->toDateString(), 'currency' => 'INR']);
        if ($hours > 0) {
            TimeEntry::create(['user_id' => $this->attorney->id, 'project_id' => $p->id, 'duration_hours' => $hours, 'entry_date' => now()->subDays(35)->toDateString(),
                'billable' => true, 'status' => 'Submitted']);
        }

        return $p;
    }

    public function test_realization_and_write_off_per_matter_and_group(): void
    {
        $this->matter('601M001INPRV', 'PRV', 50000, 10, 5000);

        $row = $this->getJson('/api/finance/profitability')->assertOk()->json('rows.0');
        $this->assertEquals(5000, $row['waived']);
        $this->assertEquals(90.0, $row['realization_pct']);
        $this->assertEquals(10.0, $row['write_off_pct']);

        $type = $this->getJson('/api/finance/profitability?by=type')->assertOk()->json('rows.0');
        $this->assertSame('Patent · Filing', $type['group']);
        $this->assertEquals(90.0, $type['realization_pct']);
    }

    public function test_attorney_view_shares_fees_by_hours_and_charges_own_time(): void
    {
        $this->matter('601M002INPRV', 'PRV', 50000, 10);

        $rows = $this->getJson('/api/finance/profitability?by=attorney')->assertOk()->json('rows');

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('a@pi.test', $rows[0]['group']);
        $this->assertEquals(50000, $rows[0]['billed']);
        $this->assertEquals(10000, $rows[0]['time_cost']);
        $this->assertEquals(40000, $rows[0]['margin']);
    }

    public function test_a_matter_without_time_goes_to_its_client_manager(): void
    {
        $this->matter('601M003INPRV', 'PRV', 20000, 0);

        $rows = $this->getJson('/api/finance/profitability?by=attorney')->assertOk()->json('rows');

        $this->assertEquals(20000, $rows[0]['billed']);
        $this->assertEquals(20000, $rows[0]['margin']);
    }

    public function test_services_that_lose_money_need_three_matters(): void
    {
        foreach (['L1', 'L2'] as $c) {
            $this->matter("601M{$c}INLOS", 'LOS', 1000, 3);           // margin -2000 each
        }
        $this->assertSame([], $this->getJson('/api/finance/profitability')->json('losing.service'));

        $this->matter('601ML3INLOS', 'LOS', 1000, 3);
        $losing = $this->getJson('/api/finance/profitability?refresh=1')->assertOk()->json('losing.service');

        $this->assertCount(1, $losing);
        $this->assertSame('LOS', $losing[0]['group']);
        $this->assertEquals(-6000, $losing[0]['margin']);
        $this->assertSame(3, $losing[0]['matters']);
    }

    public function test_trends_report_recent_and_prior_margin(): void
    {
        $this->matter('601M004INPRV', 'PRV', 50000, 10);

        $res = $this->getJson('/api/finance/profitability/trends?by=service')->assertOk();

        $this->assertCount(12, $res->json('months'));
        $series = collect($res->json('series'))->firstWhere('group', 'PRV');
        $this->assertNotNull($series);
        $this->assertEquals(50000, $series['billed_recent_3m']);
        $this->assertEquals(40000, $series['margin_recent_3m']);
        $this->assertEquals(0, $series['margin_prior_3m']);
    }

    public function test_trends_only_cover_matters_the_user_may_see_finance_for(): void
    {
        $this->matter('601M005INPRV', 'PRV', 50000, 10);
        Sanctum::actingAs($this->user('associate', 'x@pi.test'));

        $this->getJson('/api/finance/profitability/trends')->assertOk()->assertJsonPath('series', []);
    }
}
