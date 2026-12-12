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
}
