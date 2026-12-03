<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Project;
use App\Models\ProjectElevation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Docket chains: detect matters that are steps of one another, and link them (these routes were never registered). */
class ProjectChainsTest extends TestCase
{
    use RefreshDatabase;

    private Project $prv;

    private Project $cpt;

    protected function setUp(): void
    {
        parent::setUp();
        $client = Client::create(['client_code' => '990M', 'client_type' => 'organization', 'legal_name' => 'Tau Labs', 'company_name' => 'Tau Labs', 'nationality' => 'India', 'status' => 'Active']);
        $make = fn (string $service) => Project::create(['client_id' => $client->id, 'project_name' => 'Tau '.$service, 'project_code' => 'PRJ-990M001IN'.$service,
            'docket_number' => '990M001IN'.$service, 'project_type' => 'Patent', 'service_code' => $service, 'patent_office_code' => 'IN', 'status' => 'In Progress']);
        $this->prv = $make('PRV');
        $this->cpt = $make('CPT');
    }

    private function user(string $role): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $role.'@chains.test', 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    public function test_detect_then_bulk_link_creates_each_link_once(): void
    {
        Sanctum::actingAs($this->user('partner'));

        $chains = $this->getJson('/api/projects/detect-chains')->assertOk()->json('chains');
        $this->assertCount(1, $chains);
        $this->assertSame('990M001IN', $chains[0]['prefix']);
        $pair = $chains[0]['pairs'][0];
        $this->assertSame($this->prv->id, $pair['predecessor_id']);
        $this->assertSame($this->cpt->id, $pair['successor_id']);

        $this->postJson('/api/projects/bulk-link-chains', ['pairs' => [['predecessor_id' => $pair['predecessor_id'], 'successor_id' => $pair['successor_id']]]])
            ->assertOk()->assertJsonPath('created', 1);
        $this->assertSame(1, ProjectElevation::where('project_id', $this->cpt->id)->where('predecessor_project_id', $this->prv->id)->count());

        // Linked pairs are no longer offered, and linking again changes nothing.
        $this->getJson('/api/projects/detect-chains')->assertOk()->assertJsonPath('total', 0);
        $this->postJson('/api/projects/bulk-link-chains', ['pairs' => [['predecessor_id' => $this->prv->id, 'successor_id' => $this->cpt->id]]])
            ->assertOk()->assertJsonPath('created', 0)->assertJsonPath('skipped', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'bulk_link_chains']);
    }

    public function test_only_partners_and_managers_can_link_chains(): void
    {
        foreach (['associate', 'paralegal', 'finance', 'hr'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/projects/detect-chains')->assertForbidden();
            $this->postJson('/api/projects/bulk-link-chains', ['pairs' => [['predecessor_id' => $this->prv->id, 'successor_id' => $this->cpt->id]]])->assertForbidden();
            $this->postJson("/api/projects/{$this->cpt->id}/link-predecessor", ['predecessor_id' => $this->prv->id])->assertForbidden();
        }
        $this->assertSame(0, ProjectElevation::count());

        Sanctum::actingAs($this->user('manager'));
        $this->postJson("/api/projects/{$this->cpt->id}/link-predecessor", ['predecessor_id' => $this->prv->id])->assertOk();
        $this->postJson("/api/projects/{$this->cpt->id}/link-predecessor", ['predecessor_id' => $this->prv->id])->assertStatus(422);   // already linked
    }
}
