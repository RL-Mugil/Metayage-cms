<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\PatentApplication;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** patents:apply-grant-records corrects placeholder grant dates from the public record, US cases with a matching application number only. */
class ApplyGrantRecordsTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $client = Client::create(['client_code' => '940M', 'client_type' => 'organization', 'legal_name' => 'Agni', 'company_name' => 'Agni', 'nationality' => 'India', 'status' => 'Active']);
        $app = PatentApplication::create(['client_id' => $client->id, 'application_number' => '18/033,428', 'jurisdiction' => 'US', 'legal_status' => 'Granted', 'title' => 'Engine', 'grant_date' => '2026-11-05']);
        Project::create(['client_id' => $client->id, 'project_name' => 'Engine', 'project_code' => 'PRJ-2026-95001', 'docket_number' => '940M004USCPT', 'invention_number' => '004',
            'project_type' => 'Patent', 'service_code' => 'CPT', 'patent_office_code' => 'US', 'status' => 'Granted', 'patent_application_id' => $app->id]);
        $this->file = sys_get_temp_dir().'/grants-'.uniqid().'.json';
    }

    private function records(array $r): void
    {
        file_put_contents($this->file, json_encode([$r + ['docket' => '940M004USCPT', 'grant_number' => '12313024', 'grant_date' => '2025-05-27', 'application_number' => '18/033,428']]));
    }

    public function test_it_sets_the_real_grant_date_and_number_and_audit_logs_it(): void
    {
        $this->records([]);
        $this->artisan('patents:apply-grant-records', ['--path' => $this->file])->assertSuccessful();

        $app = PatentApplication::first();
        $this->assertSame('2025-05-27', $app->grant_date->toDateString());
        $this->assertSame('12313024', $app->grant_number);
        $this->assertDatabaseHas('audit_logs', ['action' => 'update', 'subject_type' => 'PatentApplication', 'subject_id' => $app->id]);
    }

    public function test_dry_run_writes_nothing_and_a_different_application_number_is_skipped(): void
    {
        $this->records([]);
        $this->artisan('patents:apply-grant-records', ['--path' => $this->file, '--dry-run' => true])->assertSuccessful();
        $this->assertSame('2026-11-05', PatentApplication::first()->grant_date->toDateString());

        $this->records(['application_number' => '17/999,999']);
        $this->artisan('patents:apply-grant-records', ['--path' => $this->file])->assertSuccessful();
        $this->assertSame('2026-11-05', PatentApplication::first()->grant_date->toDateString());
        $this->assertNull(PatentApplication::first()->grant_number);
    }
}
