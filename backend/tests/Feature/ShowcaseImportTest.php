<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InventionShowcase;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** showcases:import loads researched patent text and figures, and never clobbers what staff wrote. */
class ShowcaseImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->dir = sys_get_temp_dir().'/showcase-'.uniqid();
        mkdir($this->dir.'/figures', 0777, true);
        file_put_contents($this->dir.'/figures/fig.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $client = Client::create(['client_code' => '940M', 'client_type' => 'organization', 'legal_name' => 'Agni', 'company_name' => 'Agni', 'nationality' => 'India', 'status' => 'Active']);
        foreach (['IN', 'US'] as $office) {
            Project::create(['client_id' => $client->id, 'project_name' => 'Launch', 'project_code' => 'PRJ-'.$office, 'docket_number' => "940M003{$office}CPT", 'invention_number' => '003',
                'project_type' => 'Patent', 'patent_office_code' => $office, 'status' => 'Granted']);
        }
    }

    private function write(array $entry): void
    {
        file_put_contents($this->dir.'/940M.json', json_encode(['entries' => [$entry]]));
    }

    public function test_it_loads_and_publishes_a_showcase_shared_by_both_offices(): void
    {
        $this->write(['docket' => '940M003USCPT', 'abstract' => 'A launcher.', 'claims' => '1. A vehicle.', 'figure' => 'fig.png']);
        $this->artisan('showcases:import', ['--path' => $this->dir])->assertSuccessful();

        $s = InventionShowcase::sole();
        $this->assertSame('A launcher.', $s->abstract);
        $this->assertSame('1. A vehicle.', $s->claims);
        $this->assertTrue($s->published);
        Storage::disk('public')->assertExists($s->main_figure_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'import', 'subject_type' => 'InventionShowcase']);
    }

    public function test_dry_run_writes_nothing_and_unknown_dockets_fail(): void
    {
        $this->write(['docket' => '940M003USCPT', 'abstract' => 'A launcher.']);
        $this->artisan('showcases:import', ['--path' => $this->dir, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, InventionShowcase::count());

        $this->write(['docket' => 'NOPE', 'abstract' => 'x']);
        $this->artisan('showcases:import', ['--path' => $this->dir])->assertFailed();
    }

    public function test_it_does_not_overwrite_text_staff_already_wrote_unless_forced(): void
    {
        $project = Project::where('docket_number', '940M003INCPT')->first();
        InventionShowcase::create(['client_id' => $project->client_id, 'invention_number' => '003', 'abstract' => 'Staff wrote this', 'published' => false]);
        $this->write(['docket' => '940M003INCPT', 'abstract' => 'Imported text']);

        $this->artisan('showcases:import', ['--path' => $this->dir])->assertSuccessful();
        $this->assertSame('Staff wrote this', InventionShowcase::sole()->abstract);

        $this->artisan('showcases:import', ['--path' => $this->dir, '--force' => true])->assertSuccessful();
        $this->assertSame('Imported text', InventionShowcase::sole()->abstract);
        $this->assertTrue(InventionShowcase::sole()->published);
    }

    public function test_a_missing_figure_is_added_to_existing_text_without_touching_the_text(): void
    {
        $project = Project::where('docket_number', '940M003INCPT')->first();
        InventionShowcase::create(['client_id' => $project->client_id, 'invention_number' => '003', 'abstract' => 'Staff wrote this', 'published' => false]);
        $this->write(['docket' => '940M003INCPT', 'abstract' => 'Imported text', 'figure' => 'fig.png']);

        $this->artisan('showcases:import', ['--path' => $this->dir])->assertSuccessful();

        $s = InventionShowcase::sole();
        $this->assertSame('Staff wrote this', $s->abstract);
        $this->assertFalse($s->published);
        Storage::disk('public')->assertExists($s->main_figure_path);
    }
}
