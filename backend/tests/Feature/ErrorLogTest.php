<?php

namespace Tests\Feature;

use App\Models\OpsIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ErrorLogTest extends TestCase
{
    use RefreshDatabase;

    private function incident(array $o = []): OpsIncident
    {
        return OpsIncident::create($o + ['fingerprint' => 'fp|'.uniqid(), 'source' => 'app', 'title' => 'Something broke', 'meaning' => 'm', 'impact' => 'i', 'action' => 'a',
            'technical' => 'RuntimeException at X', 'occurrences' => 3, 'first_seen_at' => now()->subHour(), 'last_seen_at' => now(), 'status' => 'open']);
    }

    private function as(string $role): User
    {
        $u = User::factory()->create(['role' => $role, 'status' => 'Active']);
        Sanctum::actingAs($u);

        return $u;
    }

    public function test_super_admin_lists_open_incidents_with_summary_and_filters(): void
    {
        $this->as('super_admin');
        $this->incident(['title' => 'Server crash']);
        $this->incident(['title' => 'Browser blank', 'source' => 'frontend']);
        $this->incident(['title' => 'Old one', 'status' => 'resolved', 'resolved_at' => now()]);

        $all = $this->getJson('/api/ops-incidents')->assertOk();
        $this->assertSame(2, $all->json('total'));
        $this->assertSame(2, $all->json('summary.open'));
        $this->assertSame(1, $all->json('summary.open_frontend'));
        $this->assertSame(1, $all->json('summary.resolved_last_7d'));

        $this->assertSame(1, $this->getJson('/api/ops-incidents?source=frontend')->json('total'));
        $this->assertSame(1, $this->getJson('/api/ops-incidents?status=resolved')->json('total'));
        $this->assertSame(3, $this->getJson('/api/ops-incidents?status=all')->json('total'));
        $this->assertSame(1, $this->getJson('/api/ops-incidents?search=crash')->json('total'));
    }

    public function test_other_roles_are_refused(): void
    {
        $inc = $this->incident();
        foreach (['partner', 'manager', 'associate', 'finance', 'client'] as $role) {
            $this->as($role);
            $this->getJson('/api/ops-incidents')->assertForbidden();
            $this->postJson("/api/ops-incidents/{$inc->id}/resolve")->assertForbidden();
        }
        $this->assertSame('open', $inc->fresh()->status);
    }

    public function test_resolving_marks_it_resolved_and_writes_one_audit_entry(): void
    {
        $admin = $this->as('super_admin');
        $inc = $this->incident();

        $this->postJson("/api/ops-incidents/{$inc->id}/resolve")->assertOk()->assertJsonPath('status', 'resolved');
        $this->postJson("/api/ops-incidents/{$inc->id}/resolve")->assertOk();

        $this->assertNotNull($inc->fresh()->resolved_at);
        $this->assertSame(1, \App\Models\AuditLog::where('subject_type', 'OpsIncident')->where('subject_id', $inc->id)->where('user_id', $admin->id)->count());
    }

    public function test_unknown_incident_is_404(): void
    {
        $this->as('super_admin');
        $this->postJson('/api/ops-incidents/999999/resolve')->assertNotFound();
    }
}
