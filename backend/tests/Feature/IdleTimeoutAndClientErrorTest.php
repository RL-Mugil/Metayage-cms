<?php

namespace Tests\Feature;

use App\Models\OpsIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IdleTimeoutAndClientErrorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The migration that switches idle sign-out off stores a saved value; these tests exercise the config default.
        \Illuminate\Support\Facades\DB::table('system_settings')->where('key', 'idle_timeout_minutes')->delete();
        \Illuminate\Support\Facades\Cache::forget('idle_timeout_setting');
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => 'manager', 'status' => 'Active']);
    }

    public function test_session_idle_longer_than_limit_is_ended_and_redirected_to_login(): void
    {
        config(['session.idle_minutes' => 5]);

        $this->actingAs($this->staff())
            ->withSession(['last_activity_at' => now()->subMinutes(6)->timestamp])
            ->get('/clients')
            ->assertRedirect('/login?reason=idle');

        $this->assertGuest();
    }

    public function test_recent_activity_keeps_the_session_and_refreshes_the_clock(): void
    {
        config(['session.idle_minutes' => 5]);

        $this->actingAs($this->staff())
            ->withSession(['last_activity_at' => now()->subMinutes(2)->timestamp])
            ->get('/clients')
            ->assertSuccessful();

        $this->assertAuthenticated();
        $this->assertGreaterThanOrEqual(now()->subMinute()->timestamp, (int) session('last_activity_at'));
    }

    public function test_idle_limit_can_be_disabled(): void
    {
        config(['session.idle_minutes' => 0]);

        $this->actingAs($this->staff())
            ->withSession(['last_activity_at' => now()->subHours(3)->timestamp])
            ->get('/clients')
            ->assertSuccessful();
    }

    public function test_super_admin_setting_overrides_the_default_and_zero_turns_it_off(): void
    {
        config(['session.idle_minutes' => 5]);
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'Active']);

        $this->actingAs($admin, 'sanctum')->putJson('/api/settings/switches', ['idle_timeout_minutes' => 0])
            ->assertOk()->assertJsonPath('idle_timeout_minutes', 0);

        $this->actingAs($admin)
            ->withSession(['last_activity_at' => now()->subHours(3)->timestamp])
            ->get('/clients')
            ->assertSuccessful();
    }

    public function test_only_super_admin_can_change_the_idle_setting_and_the_value_is_bounded(): void
    {
        $this->actingAs($this->staff(), 'sanctum')->putJson('/api/settings/switches', ['idle_timeout_minutes' => 0])->assertForbidden();

        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'Active']);
        $this->actingAs($admin, 'sanctum')->putJson('/api/settings/switches', ['idle_timeout_minutes' => 481])->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->putJson('/api/settings/switches', ['idle_timeout_minutes' => 15])
            ->assertOk()->assertJsonPath('idle_timeout_minutes', 15);
    }

    public function test_public_error_report_is_filed_without_login_and_scrubbed(): void
    {
        $this->postJson('/api/client-errors/public', [
            'kind' => 'error',
            'message' => 'Cannot read x for jane.doe@example.com',
            'stack' => "Error: boom\n    at Login (https://login.example/build/app.js:1:2)",
            'url' => '/login?token=secret',
        ])->assertStatus(202);

        $incident = OpsIncident::where('source', 'frontend')->firstOrFail();
        $this->assertStringStartsWith('frontend-anon|', $incident->fingerprint);
        $this->assertStringNotContainsString('jane.doe@example.com', $incident->technical);
        $this->assertStringNotContainsString('secret', $incident->technical);
    }

    public function test_public_error_report_rejects_render_kind_and_oversized_message(): void
    {
        $this->postJson('/api/client-errors/public', ['kind' => 'render', 'message' => 'x'])->assertStatus(422);
        $this->postJson('/api/client-errors/public', ['kind' => 'error', 'message' => str_repeat('a', 301)])->assertStatus(422);
    }

    public function test_repeated_errors_are_counted_not_duplicated(): void
    {
        $payload = ['kind' => 'error', 'message' => 'Same failure'];
        $this->postJson('/api/client-errors/public', $payload)->assertStatus(202);
        $this->postJson('/api/client-errors/public', $payload)->assertStatus(202);

        $this->assertSame(1, OpsIncident::where('source', 'frontend')->count());
        $this->assertSame(2, (int) OpsIncident::where('source', 'frontend')->value('occurrences'));
    }

    public function test_authenticated_error_report_requires_login(): void
    {
        $this->postJson('/api/client-errors', ['kind' => 'render', 'message' => 'x'])->assertStatus(401);

        $this->actingAs($this->staff(), 'sanctum')
            ->postJson('/api/client-errors', ['kind' => 'render', 'message' => 'Boom'])
            ->assertStatus(202);
        $this->assertStringStartsWith('frontend|', OpsIncident::where('source', 'frontend')->value('fingerprint'));
    }

    public function test_prune_removes_frontend_incidents_after_seven_days_even_if_open(): void
    {
        $old = OpsIncident::create(['fingerprint' => 'frontend|old', 'source' => 'frontend', 'title' => 't', 'meaning' => 'm', 'impact' => 'i', 'action' => 'a',
            'first_seen_at' => now()->subDays(9), 'last_seen_at' => now()->subDays(8), 'status' => 'open']);
        $fresh = OpsIncident::create(['fingerprint' => 'frontend|new', 'source' => 'frontend', 'title' => 't', 'meaning' => 'm', 'impact' => 'i', 'action' => 'a',
            'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subDay(), 'status' => 'open']);

        $this->artisan('ops:prune-operational', ['--days' => 7])->assertSuccessful();

        $this->assertDatabaseMissing('ops_incidents', ['id' => $old->id]);
        $this->assertDatabaseHas('ops_incidents', ['id' => $fresh->id]);
    }
}
