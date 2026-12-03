<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InventionShowcase;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\User;
use App\Services\PatentProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** My IP Assets: the granted-patent showcase, pending-patent progress, and who may read or write what. */
class IpAssetsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;
    private Client $other;
    private User $clientLogin;
    private User $partner;
    private Project $granted;
    private Project $pending;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partner = User::create(['name' => 'Partner', 'email' => 'p@assets.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $this->clientLogin = User::create(['name' => 'Client Admin', 'email' => 'ca@assets.test', 'password' => bcrypt('password'), 'role' => 'client_admin', 'status' => 'Active']);
        $this->client = Client::create(['client_code' => '397Y', 'client_type' => 'organization', 'legal_name' => 'Agni Labs', 'company_name' => 'Agni Labs',
            'nationality' => 'India', 'status' => 'Active', 'portal_enabled' => true, 'portal_user_id' => $this->clientLogin->id]);
        $this->other = Client::create(['client_code' => '398Y', 'client_type' => 'organization', 'legal_name' => 'Other Co', 'company_name' => 'Other Co', 'nationality' => 'India', 'status' => 'Active']);

        $app = PatentApplication::create(['client_id' => $this->client->id, 'application_number' => 'GB2300001', 'jurisdiction' => 'GB', 'legal_status' => 'Granted',
            'title' => 'Launch vehicle', 'filing_date' => '2023-03-01', 'grant_number' => 'GB1234567', 'grant_date' => '2025-06-10']);
        $this->granted = Project::create(['client_id' => $this->client->id, 'project_name' => 'Launch vehicle', 'invention_title' => 'COMBINED LAUNCH VEHICLE AND SATELLITE SYSTEM', 'project_code' => 'PRJ-2026-90001',
            'docket_number' => '397Y003GBNPV', 'invention_number' => '003', 'project_type' => 'Patent', 'service_code' => 'NPV', 'patent_office_code' => 'GB', 'status' => 'Granted', 'patent_application_id' => $app->id]);
        $this->pending = Project::create(['client_id' => $this->client->id, 'project_name' => 'Engine', 'project_code' => 'PRJ-2026-90002', 'docket_number' => '397Y001INCPT',
            'invention_number' => '001', 'project_type' => 'Patent', 'service_code' => 'CPT', 'patent_office_code' => 'IN', 'status' => 'In Progress', 'filing_date' => now()->subYear()->toDateString()]);
        Project::create(['client_id' => $this->other->id, 'project_name' => 'Secret', 'project_code' => 'PRJ-2026-90003', 'docket_number' => '398Y001INCPT', 'invention_number' => '001',
            'project_type' => 'Patent', 'patent_office_code' => 'IN', 'status' => 'Granted']);
    }

    public function test_client_sees_own_granted_and_pending_assets_only(): void
    {
        Sanctum::actingAs($this->clientLogin);
        $body = $this->getJson('/api/ip-assets')->assertOk()->json();
        $this->assertCount(1, $body['granted']);
        $this->assertSame('GB', $body['granted'][0]['office']);
        $this->assertSame('GB1234567', $body['granted'][0]['grant_number']);
        $this->assertSame('COMBINED LAUNCH VEHICLE AND SATELLITE SYSTEM', $body['granted'][0]['title']);
        $this->assertCount(1, $body['in_progress']);
        $this->assertSame('filed', $body['in_progress'][0]['progress']['milestone']);
        $this->assertSame(30, $body['in_progress'][0]['progress']['percent']);
    }

    public function test_unpublished_showcase_text_is_hidden_from_the_client_until_published(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->partner);
        $this->putJson("/api/ip-assets/{$this->granted->id}", ['abstract' => 'A reusable launcher.', 'applications' => 'Small satellite launches'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'update', 'subject_type' => 'InventionShowcase']);

        Sanctum::actingAs($this->clientLogin);
        $this->assertNull($this->getJson("/api/ip-assets/{$this->granted->id}")->assertOk()->json('showcase'));

        Sanctum::actingAs($this->partner);
        $this->putJson("/api/ip-assets/{$this->granted->id}", ['published' => true])->assertOk();

        Sanctum::actingAs($this->clientLogin);
        $this->assertSame('A reusable launcher.', $this->getJson("/api/ip-assets/{$this->granted->id}")->assertOk()->json('showcase.abstract'));
    }

    public function test_a_client_cannot_write_the_showcase_or_reach_another_clients_asset(): void
    {
        Sanctum::actingAs($this->clientLogin);
        $this->putJson("/api/ip-assets/{$this->granted->id}", ['abstract' => 'x'])->assertForbidden();
        $this->postJson("/api/ip-assets/{$this->granted->id}/figure", ['figure' => UploadedFile::fake()->image('f.png')])->assertForbidden();
        $foreign = Project::where('client_id', $this->other->id)->first();
        $this->getJson("/api/ip-assets/{$foreign->id}")->assertNotFound();
        $this->assertSame(0, InventionShowcase::count());
    }

    public function test_staff_can_upload_a_figure_and_the_client_sees_it_once_published(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->partner);
        $this->postJson("/api/ip-assets/{$this->granted->id}/figure", ['figure' => UploadedFile::fake()->image('fig.png', 600, 400)])->assertOk();
        $this->putJson("/api/ip-assets/{$this->granted->id}", ['published' => true])->assertOk();
        $path = InventionShowcase::first()->main_figure_path;
        Storage::disk('public')->assertExists($path);

        Sanctum::actingAs($this->clientLogin);
        $this->assertNotNull($this->getJson('/api/ip-assets')->json('granted.0.figure_url'));
    }

    public function test_the_showcase_is_shared_by_every_office_of_the_invention(): void
    {
        $us = Project::create(['client_id' => $this->client->id, 'project_name' => 'Launch vehicle US', 'project_code' => 'PRJ-2026-90004', 'docket_number' => '397Y003USNPV',
            'invention_number' => '003', 'project_type' => 'Patent', 'service_code' => 'NPV', 'patent_office_code' => 'US', 'status' => 'Granted']);
        Sanctum::actingAs($this->partner);
        $this->putJson("/api/ip-assets/{$this->granted->id}", ['abstract' => 'Shared text', 'published' => true])->assertOk();
        $this->assertSame(1, InventionShowcase::count());

        Sanctum::actingAs($this->clientLogin);
        $detail = $this->getJson("/api/ip-assets/{$us->id}")->assertOk()->json();
        $this->assertSame('Shared text', $detail['showcase']['abstract']);
        $this->assertEqualsCanonicalizing(['GB', 'US'], collect($detail['offices'])->pluck('office')->all());
    }

    public function test_ai_draft_returns_text_for_staff_to_edit_and_saves_nothing(): void
    {
        config(['services.groq.api_key' => 'test-key']);
        Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'abstract' => 'A launcher.', 'applications' => 'Small satellite launch.', 'advantages' => ['Lower cost', 'Reusable'], 'uniqueness' => 'Shared stage.',
        ])]]]])]);
        Sanctum::actingAs($this->partner);

        $res = $this->postJson("/api/ip-assets/{$this->granted->id}/ai-draft", ['source_text' => str_repeat('A launch vehicle with a shared propulsion stage. ', 10)])->assertOk();
        $this->assertSame('A launcher.', $res->json('draft.abstract'));
        $this->assertSame("Lower cost\nReusable", $res->json('draft.advantages'));
        $this->assertNull(InventionShowcase::first()->abstract);          // a draft is never saved or published
        $this->assertFalse(InventionShowcase::first()->published);
        $this->assertNotNull(InventionShowcase::first()->ai_drafted_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai_draft', 'subject_type' => 'InventionShowcase']);
    }

    public function test_ai_draft_is_refused_for_pending_patents_and_for_clients(): void
    {
        config(['services.groq.api_key' => 'test-key']);
        Http::fake();
        $text = str_repeat('A pending invention description. ', 10);

        Sanctum::actingAs($this->partner);
        $this->postJson("/api/ip-assets/{$this->pending->id}/ai-draft", ['source_text' => $text])->assertStatus(422);

        Sanctum::actingAs($this->clientLogin);
        $this->postJson("/api/ip-assets/{$this->granted->id}/ai-draft", ['source_text' => $text])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_progress_ladder_moves_with_the_milestones(): void
    {
        $svc = new PatentProgressService;
        $app = new PatentApplication(['filing_date' => '2024-01-10', 'publication_date' => '2025-07-10', 'rfe_filed_date' => '2025-08-01']);
        $project = new Project(['status' => 'In Progress', 'service_code' => 'FER', 'patent_office_code' => 'IN']);
        $project->setRelation('patentApplication', $app);

        $p = $svc->forGroup(collect([$project]), 'IN', now()->setDate(2026, 1, 10));
        $this->assertSame('fer_received', $p['milestone']);
        $this->assertSame(60, $p['percent']);
        $this->assertSame('Reply to examination report filed', $p['next_label']);
        $this->assertSame(731, $p['elapsed_days']);
        $this->assertSame(50, $p['timeline_percent']);
    }
}
