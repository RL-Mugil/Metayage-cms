<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenewalsSectionTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        return User::create([
            'name' => 'Partner User', 'email' => 'partner@test.local', 'password' => bcrypt('password'),
            'role' => 'partner', 'status' => 'Active',
        ]);
    }

    private function makeProject(Client $client, string $code, ?string $service, string $status = 'Open'): Project
    {
        return Project::create([
            'project_code' => $code, 'docket_number' => $code, 'project_name' => $code,
            'client_id' => $client->id, 'project_type' => 'Patent', 'patent_office_code' => 'IN',
            'service_code' => $service, 'status' => $status,
        ]);
    }

    private function fixtures(): void
    {
        $client = Client::create([
            'company_name' => 'Test Client', 'client_code' => 'C01M', 'entity_type' => 'Corporation',
            'industry' => 'Tech', 'status' => 'Active',
        ]);
        $this->makeProject($client, 'C01M001INFIL', 'FIL');
        $this->makeProject($client, 'C01M002INNONE', null);
        $this->makeProject($client, 'C01M003INREN', 'REN');
        $this->makeProject($client, 'C01M004INRNF', 'rnf');
    }

    public function test_projects_section_excludes_renewals_in_list_and_stats(): void
    {
        Sanctum::actingAs($this->staff());
        $this->fixtures();

        $list = $this->getJson('/api/projects?section=projects')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['C01M001INFIL', 'C01M002INNONE'], array_column($list, 'docket_number'));

        $this->getJson('/api/projects/stats?section=projects')->assertOk()->assertJsonPath('total', 2);
    }

    public function test_renewals_section_returns_only_ren_and_rnf(): void
    {
        Sanctum::actingAs($this->staff());
        $this->fixtures();

        $list = $this->getJson('/api/projects?section=renewals')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['C01M003INREN', 'C01M004INRNF'], array_column($list, 'docket_number'));

        $this->getJson('/api/projects/stats?section=renewals')->assertOk()->assertJsonPath('total', 2);
    }

    public function test_no_section_keeps_everything_for_pickers(): void
    {
        Sanctum::actingAs($this->staff());
        $this->fixtures();

        $this->getJson('/api/projects/stats')->assertOk()->assertJsonPath('total', 4);
    }

    public function test_renewals_page_is_served(): void
    {
        $this->actingAs($this->staff())->get('/renewals')->assertOk();
    }

    public function test_renewal_deadline_is_the_next_unpaid_renewal_not_the_matter_deadline(): void
    {
        Sanctum::actingAs($this->staff());
        $client = Client::create([
            'company_name' => 'Test Client', 'client_code' => 'C01M', 'entity_type' => 'Corporation',
            'industry' => 'Tech', 'status' => 'Active',
        ]);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => '2021000001', 'jurisdiction' => 'IN', 'filing_date' => '2021-03-24']);
        $project = $this->makeProject($client, 'C01M010INREN', 'REN');
        $project->update(['patent_application_id' => $app->id, 'hard_deadline' => '2020-01-01']);

        RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => 4, 'due_date' => now()->subDays(10)->toDateString(), 'status' => 'Paid', 'paid_at' => now()->subDays(40)->toDateString()]);
        RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => 5, 'due_date' => now()->addDays(20)->toDateString(), 'status' => 'Unpaid']);
        RenewalSchedule::create(['patent_application_id' => $app->id, 'renewal_year' => 6, 'due_date' => now()->addDays(385)->toDateString(), 'status' => 'Unpaid']);

        $row = $this->getJson('/api/projects?section=renewals')->assertOk()->json('data.0');
        $this->assertSame(now()->addDays(20)->toDateString(), substr($row['hard_deadline'], 0, 10));
        $this->assertSame(1, $row['renewals_paid']);
        $this->assertSame(3, $row['renewals_total']);
        $this->assertSame(5, $row['next_renewal_year']);

        $this->getJson('/api/projects/stats?section=renewals')->assertOk()
            ->assertJsonPath('due_30', 1)->assertJsonPath('due_90', 1)->assertJsonPath('overdue', 0);
        $this->getJson('/api/projects?section=renewals&due_within=30')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/projects?section=renewals&overdue=1')->assertOk()->assertJsonPath('total', 0);
    }
}
