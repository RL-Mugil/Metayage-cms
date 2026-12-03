<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http};
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The super admin's "Stop Zoho sync" switch: nothing is read from Zoho while it is on; writing to Zoho is untouched. */
class ZohoSyncStopTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Integration::create(['slug' => 'zoho', 'name' => 'Zoho Books', 'description' => 'Accounting', 'category' => 'Finance',
            'initials' => 'ZB', 'color' => 'red', 'connected' => true,
            'config' => ['client_id' => 'test', 'client_secret' => encrypt('secret'), 'refresh_token' => encrypt('refresh'), 'organization_id' => '123', 'region' => 'in']]);
        Cache::put('zoho_access_token:in:123', 'fake-token', 86400);
    }

    private function user(string $role): User
    {
        return User::create(['name' => ucfirst($role), 'email' => "{$role}@zstop.test", 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    public function test_only_a_super_admin_can_stop_and_resume_the_sync(): void
    {
        Sanctum::actingAs($this->user('partner'));
        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => true])->assertForbidden();

        Sanctum::actingAs($this->user('super_admin'));
        $this->getJson('/api/settings/switches')->assertOk()->assertJsonPath('zoho_sync_paused', false);
        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => true])->assertOk()->assertJsonPath('zoho_sync_paused', true);
        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => false])->assertOk()->assertJsonPath('zoho_sync_paused', false);
    }

    public function test_while_stopped_no_command_calls_zoho(): void
    {
        Http::fake();   // any request would be recorded
        Sanctum::actingAs($this->user('super_admin'));
        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => true])->assertOk();

        foreach (['zoho:poll', 'zoho:sync', 'zoho:sync --scheduled', 'zoho:reconcile-deleted', 'zoho:reconcile-payments', 'zoho:process-deletions'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        Http::assertNothingSent();
    }

    public function test_while_stopped_the_manual_sync_buttons_are_refused(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);   // the full-sync routes allow one call an hour
        Http::fake();
        Sanctum::actingAs($this->user('super_admin'));
        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => true])->assertOk();

        $this->postJson('/api/integrations/zoho/sync')->assertStatus(423);
        $this->postJson('/api/integrations/zoho/emergency-sync')->assertStatus(423);
        $this->postJson('/api/integrations/zoho/addon-sync')->assertStatus(423);

        Http::assertNothingSent();
    }

    public function test_resuming_lets_the_poll_read_zoho_again(): void
    {
        Http::fake(fn () => Http::response(['invoices' => [], 'estimates' => [], 'page_context' => ['has_more_page' => false]]));
        Sanctum::actingAs($this->user('super_admin'));
        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => true])->assertOk();
        $this->artisan('zoho:poll')->assertSuccessful();
        Http::assertNothingSent();

        $this->putJson('/api/settings/switches', ['zoho_sync_paused' => false])->assertOk();
        $this->artisan('zoho:poll')->assertSuccessful();
        Http::assertSent(fn ($request) => str_contains((string) $request->url(), 'zohoapis'));
    }
}
