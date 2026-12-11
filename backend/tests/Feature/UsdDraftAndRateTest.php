<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ExchangeRate;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\User;
use App\Services\Fx\FxRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The dollar rate is rounded up for new documents, and Projects raises a prefilled USD draft in one tap. */
class UsdDraftAndRateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => 'ad@test.local', 'password' => bcrypt('password'), 'role' => 'super_admin', 'status' => 'Active']);
    }

    private function rate(float $r, bool $manual = false): void
    {
        ExchangeRate::create(['base' => 'USD', 'quote' => 'INR', 'rate' => $r, 'rate_date' => now()->toDateString(), 'published_at' => now()->subMinute(), 'source' => 'test', 'manual' => $manual]);
    }

    private function usdCase(string $code = '616Y'): Project
    {
        $c = Client::create(['company_name' => "Client {$code}", 'client_code' => $code, 'entity_type' => 'Corporation', 'industry' => 'Tech', 'status' => 'Active']);

        return Project::create(['project_code' => "PRJ-{$code}", 'docket_number' => "{$code}001EP70E", 'project_name' => 'A system', 'client_id' => $c->id, 'project_type' => 'Patent',
            'patent_office_code' => 'EP', 'service_code' => '70E', 'invention_number' => '001', 'status' => 'Open']);
    }

    public function test_the_published_rate_is_rounded_up_but_a_rate_typed_by_finance_is_not(): void
    {
        $this->rate(92.33);
        $at = app(FxRateService::class)->at();
        $this->assertSame(93.0, $at['rate']);
        $this->assertSame(92.33, $at['raw_rate']);

        ExchangeRate::query()->delete();
        $this->rate(93.0);
        $this->assertSame(93.0, app(FxRateService::class)->at()['rate']);

        ExchangeRate::query()->delete();
        $this->rate(92.33, true);
        $this->assertSame(92.33, app(FxRateService::class)->at()['rate'], 'a manual rate is used as typed');
    }

    public function test_one_tap_creates_a_draft_usd_invoice_prefilled_and_valued_at_the_rounded_rate(): void
    {
        Sanctum::actingAs($this->admin());
        $this->rate(92.33);
        $project = $this->usdCase();
        PatentInvoiceIn::create(['type' => 'quote', 'status' => 'Sent', 'client_id' => $project->client_id, 'project_id' => $project->id, 'docket_number' => $project->docket_number, 'invoice_uin' => $project->docket_number,
            'currency' => 'USD', 'patent_office_fees' => 100, 'service_fees' => 900, 'other_expenses' => 0, 'invoice_amount' => 1000, 'source' => 'portal']);

        $r = $this->postJson("/api/usd-billing/projects/{$project->id}/draft", ['type' => 'invoice'])->assertCreated();
        $doc = PatentInvoiceIn::findOrFail($r->json('id'));
        $this->assertSame('Draft', $doc->status);
        $this->assertSame('invoice', $doc->type);
        $this->assertSame('USD', $doc->currency);
        $this->assertSame('export_lut', $doc->supply_type);
        $this->assertEquals(93.0, (float) $doc->exchange_rate);
        $this->assertEquals(900.0, (float) $doc->service_fees, 'fees come from the case quote');
        $this->assertEquals(0.0, (float) $doc->igst_amount);
        $this->assertSame($project->docket_number, $doc->docket_number);
    }

    public function test_one_tap_without_a_quote_leaves_the_fees_at_zero_and_needs_a_rate_and_a_usd_client(): void
    {
        Sanctum::actingAs($this->admin());
        $project = $this->usdCase();
        $this->postJson("/api/usd-billing/projects/{$project->id}/draft", ['type' => 'quote'])->assertStatus(422);   // no rate on file

        $this->rate(92.33);
        $r = $this->postJson("/api/usd-billing/projects/{$project->id}/draft", ['type' => 'quote'])->assertCreated();
        $this->assertEquals(0.0, (float) PatentInvoiceIn::findOrFail($r->json('id'))->service_fees);

        $inr = $this->usdCase('940M');
        $this->postJson("/api/usd-billing/projects/{$inr->id}/draft", ['type' => 'invoice'])->assertStatus(422);
    }
}
