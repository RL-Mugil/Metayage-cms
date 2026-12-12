<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RenewalLateFeesSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $role.'@test.local', 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function payload(): array
    {
        $row = ['extension_monthly' => 480, 'restoration' => 2400, 'additional_restoration' => 4800];

        return ['mode' => 'physical', 'tier_a' => ['efiling' => $row, 'physical' => $row], 'tier_b' => ['efiling' => $row, 'physical' => $row]];
    }

    public function test_partner_saves_late_fees_and_it_is_audited(): void
    {
        Sanctum::actingAs($this->user('partner'));

        $this->putJson('/api/settings/renewal-late-fees', $this->payload())->assertOk()->assertJsonPath('tier_a.efiling.extension_monthly', 480);

        $saved = json_decode(DB::table('system_settings')->where('key', 'renewal_late_fees')->value('value'), true);
        $this->assertSame('physical', $saved['mode']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'update_renewal_late_fees']);
    }

    public function test_other_roles_cannot_change_late_fees(): void
    {
        Sanctum::actingAs($this->user('associate'));

        $this->putJson('/api/settings/renewal-late-fees', $this->payload())->assertForbidden();
    }

    public function test_negative_amount_is_rejected(): void
    {
        Sanctum::actingAs($this->user('super_admin'));
        $payload = $this->payload();
        $payload['tier_a']['efiling']['extension_monthly'] = -5;

        $this->putJson('/api/settings/renewal-late-fees', $payload)->assertUnprocessable();
    }
}
