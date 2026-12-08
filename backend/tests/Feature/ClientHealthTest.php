<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Client;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\User;
use App\Services\Analytics\ClientHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientHealthTest extends TestCase
{
    use RefreshDatabase;

    private function client(string $code, bool $portal = false): Client
    {
        return Client::create(['client_code' => $code, 'client_type' => 'organization', 'legal_name' => "Client {$code}", 'company_name' => "Client {$code}",
            'nationality' => 'India', 'status' => 'Active', 'portal_enabled' => $portal]);
    }

    private function user(string $role, string $email): User
    {
        return User::create(['name' => $role, 'email' => $email, 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function invoice(Client $c, int $ageDays, int $terms, float $balance): PatentInvoiceIn
    {
        static $n = 0;
        $n++;

        return PatentInvoiceIn::create(['type' => 'invoice', 'status' => 'Sent', 'source' => 'manual', 'client_id' => $c->id, 'invoice_uin' => "H{$n}",
            'service_fees' => 1000, 'invoice_amount' => 1000, 'total_bcy' => 1000, 'balance_due' => $balance, 'exchange_rate' => 1, 'currency' => 'INR',
            'payment_status' => $balance > 0 ? 'Pending' : 'Confirmed',
            'invoice_date' => now()->subDays($ageDays)->toDateString(), 'due_date' => now()->subDays($ageDays)->addDays($terms)->toDateString()]);
    }

    public function test_combine_rescales_over_the_parts_that_have_data(): void
    {
        $w = ['payment' => 30, 'responsiveness' => 20, 'satisfaction' => 20, 'engagement' => 15, 'volume' => 15];

        $this->assertSame(80, ClientHealth::combine(['payment' => 80, 'responsiveness' => null, 'satisfaction' => null, 'engagement' => null, 'volume' => null], $w));
        $this->assertSame(80, ClientHealth::combine(['payment' => 100, 'responsiveness' => 50, 'satisfaction' => null, 'engagement' => null, 'volume' => null], $w));   // (100x30 + 50x20) / 50
        $this->assertNull(ClientHealth::combine(['payment' => null], $w));
    }

    public function test_a_late_paying_client_with_overdue_billing_is_flagged_at_risk(): void
    {
        $bad = $this->client('801M');
        $this->invoice($bad, 120, 30, 1000);      // 90 days overdue, unpaid
        $this->invoice($bad, 100, 30, 1000);
        $good = $this->client('802M');
        $this->invoice($good, 60, 30, 0);
        $this->invoice($good, 40, 30, 0);
        foreach ([$bad, $good] as $c) {
            Project::create(['project_code' => "H{$c->id}", 'docket_number' => "H{$c->id}", 'client_id' => $c->id, 'project_type' => 'Patent', 'project_name' => 'M', 'status' => 'Open']);
        }

        $this->assertSame(2, app(ClientHealth::class)->refresh());

        $b = DB::table('client_health_scores')->where('client_id', $bad->id)->first();
        $g = DB::table('client_health_scores')->where('client_id', $good->id)->first();
        $this->assertTrue((bool) $b->at_risk);
        $this->assertLessThan($g->score, $b->score);
        $this->assertStringContainsString('overdue', implode(' ', json_decode($b->reasons, true)));
        $this->assertFalse((bool) $g->at_risk);
    }

    public function test_stale_approvals_lower_responsiveness(): void
    {
        $c = $this->client('803M');
        $this->invoice($c, 20, 30, 0);
        $staff = $this->user('partner', 'p@ch.test');
        $approval = Approval::create(['requester_id' => $staff->id, 'approver_id' => $staff->id, 'client_id' => $c->id, 'type' => 'client', 'subject_type' => 'Quote', 'subject_id' => 1, 'title' => 'Approve quote', 'status' => 'Pending']);
        DB::table('approvals')->where('id', $approval->id)->update(['created_at' => now()->subDays(30)]);

        app(ClientHealth::class)->refresh();

        $components = json_decode(DB::table('client_health_scores')->where('client_id', $c->id)->value('components'), true);
        $this->assertEquals(80, $components['responsiveness']);
    }

    public function test_login_rollup_counts_days_per_client_before_the_audit_log_is_pruned(): void
    {
        $c = $this->client('804M', true);
        $portalUser = $this->user('client', 'portal@ch.test');
        $c->update(['portal_user_id' => $portalUser->id]);
        foreach ([now(), now()->subDay(), now()->subDay()] as $when) {
            DB::table('audit_logs')->insert(['user_id' => $portalUser->id, 'action' => 'login', 'created_at' => $when]);
        }

        app(ClientHealth::class)->rollupActivity();

        $this->assertSame(3, (int) DB::table('client_activity_daily')->where('client_id', $c->id)->sum('logins'));
        $this->assertSame(2, DB::table('client_activity_daily')->where('client_id', $c->id)->count());
    }

    public function test_health_scores_are_staff_only_and_never_in_portal_responses(): void
    {
        $c = $this->client('805M', true);
        $this->invoice($c, 20, 30, 0);
        app(ClientHealth::class)->refresh();
        $portalUser = $this->user('client', 'cp@ch.test');
        $c->update(['portal_user_id' => $portalUser->id]);

        $this->actingAs($this->user('manager', 'm@ch.test'))->getJson('/api/analytics/client-health')->assertOk()->assertJsonPath('summary.scored', 1);
        foreach (['client', 'associate', 'finance', 'paralegal'] as $role) {
            $this->actingAs($this->user($role, "{$role}@ch.test"))->getJson('/api/analytics/client-health')->assertForbidden();
        }

        $hub = $this->actingAs($portalUser)->getJson('/api/client-hub');
        $this->assertStringNotContainsString('health', strtolower($hub->getContent()));
        $this->assertStringNotContainsString('at_risk', $hub->getContent());
    }
}
