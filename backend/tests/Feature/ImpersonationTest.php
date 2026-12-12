<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** A super admin signs in as another login and returns without logging out. */
class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email, string $status = 'Active'): User
    {
        return User::create(['name' => ucfirst($role).' '.$email, 'email' => $email, 'password' => bcrypt('password'), 'role' => $role, 'status' => $status]);
    }

    private function roundTrip(string $role, string $email): void
    {
        $admin = $this->user('super_admin', 'a@t.test');
        $target = $this->user($role, $email);
        // The session holds the admin's password hash (Sanctum AuthenticateSession); it must not survive the swap.
        $this->actingAs($admin)->withSession(['password_hash_web' => 'admin-hash'])->post("/impersonate/{$target->id}")->assertRedirect('/');
        $this->assertNull(session('password_hash_web'));
        $this->assertSame($target->id, session(Auth::guard('web')->getName()));
        $this->assertSame($admin->id, session('impersonator_id'));

        session(['password_hash_web' => 'target-hash']);
        $this->post('/impersonate/stop')->assertRedirect();
        $this->assertNull(session('password_hash_web'));
        $this->assertSame($admin->id, session(Auth::guard('web')->getName()));
        $this->assertNull(session('impersonator_id'));
        $this->assertSame(1, AuditLog::where('action', 'impersonate_start')->where('user_id', $admin->id)->count());
        $this->assertSame(1, AuditLog::where('action', 'impersonate_stop')->where('user_id', $admin->id)->count());
    }

    public function test_super_admin_signs_in_as_staff_and_returns(): void
    {
        $this->roundTrip('paralegal', 'p@t.test');
    }

    public function test_super_admin_signs_in_as_a_client_and_returns(): void
    {
        $this->roundTrip('client', 'c@t.test');
    }

    public function test_it_refuses_non_admins_super_admins_self_suspended_and_nested_starts(): void
    {
        $admin = $this->user('super_admin', 'a@t.test');
        $other = $this->user('super_admin', 'o@t.test');
        $suspended = $this->user('associate', 's@t.test', 'Suspended');
        $staff = $this->user('associate', 'x@t.test');

        $this->actingAs($staff)->post("/impersonate/{$admin->id}")->assertForbidden();
        $this->actingAs($admin)->post("/impersonate/{$other->id}")->assertForbidden();
        $this->actingAs($admin)->post("/impersonate/{$admin->id}")->assertStatus(422);
        $this->actingAs($admin)->post("/impersonate/{$suspended->id}")->assertStatus(422);

        $this->actingAs($admin)->post("/impersonate/{$staff->id}")->assertRedirect('/');
        // The impersonated login is not a super admin, so a nested start is refused outright.
        $this->post("/impersonate/{$this->user('manager', 'm@t.test')->id}")->assertForbidden();
    }

    public function test_actions_while_impersonating_name_the_real_actor_and_passwords_are_protected(): void
    {
        $admin = $this->user('super_admin', 'a@t.test');
        $staff = $this->user('associate', 'x@t.test');
        $this->actingAs($admin)->post("/impersonate/{$staff->id}");

        $log = AuditLog::create(['user_id' => $staff->id, 'action' => 'create', 'subject_type' => 'Client', 'subject_id' => 1, 'metadata' => ['k' => 'v']]);
        $this->assertSame($admin->id, $log->fresh()->metadata['impersonated_by']);
        $this->assertSame('v', $log->fresh()->metadata['k']);

        $this->withHeaders(['Referer' => 'http://localhost'])->putJson('/api/settings/password', ['current_password' => 'password', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1'])->assertForbidden();
    }

    public function test_stop_ends_the_session_if_the_admin_was_suspended_meanwhile(): void
    {
        $admin = $this->user('super_admin', 'a@t.test');
        $staff = $this->user('associate', 'x@t.test');
        $this->actingAs($admin)->post("/impersonate/{$staff->id}");
        $admin->update(['status' => 'Suspended']);
        $this->post('/impersonate/stop')->assertRedirect('/login');
        $this->assertNull(session(Auth::guard('web')->getName()));
    }

    public function test_search_is_for_super_admins_and_lists_only_active_non_super_admins(): void
    {
        $admin = $this->user('super_admin', 'a@t.test');
        $this->user('associate', 'jane@t.test');
        $this->user('associate', 'janet@t.test', 'Suspended');
        $this->user('super_admin', 'jane2@t.test');

        $r = $this->actingAs($admin)->getJson('/api/impersonation/users?q=jane')->assertOk();
        $this->assertSame(['jane@t.test'], collect($r->json())->pluck('email')->all());
        $this->actingAs($this->user('manager', 'm@t.test'))->getJson('/api/impersonation/users?q=jane')->assertForbidden();
    }
}
