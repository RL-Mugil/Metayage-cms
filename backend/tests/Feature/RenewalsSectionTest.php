<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Project;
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
}
